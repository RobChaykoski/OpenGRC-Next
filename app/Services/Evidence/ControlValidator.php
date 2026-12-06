<?php

namespace App\Services\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSeverity;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Network\NetworkBaselineEnricher;
use App\Services\Stig\CciMap;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Evaluate validation rules against the latest evidence per asset.
 *
 * One validation row is written per rule and asset. A rule that covers a fleet
 * therefore reports the failing host, not the last host that happened to send
 * data.
 */
class ControlValidator
{
    public function __construct(
        protected ValidationRuleEvaluator $evaluator,
        protected FindingManager $findings,
        protected NetworkBaselineEnricher $enricher,
        protected CciMap $ccis,
    ) {}

    public function validateAll(): ValidationRun
    {
        $run = new ValidationRun;

        ControlValidationRule::query()
            ->where('enabled', true)
            ->orderBy('id')
            ->each(fn (ControlValidationRule $rule) => $this->validateRule($rule, $run));

        return $run;
    }

    public function validateControl(Control $control): ValidationRun
    {
        $run = new ValidationRun;

        ControlValidationRule::query()
            ->where('control_id', $control->getKey())
            ->where('enabled', true)
            ->orderBy('id')
            ->each(fn (ControlValidationRule $rule) => $this->validateRule($rule, $run));

        return $run;
    }

    public function validateSource(EvidenceSource $source): ValidationRun
    {
        $run = new ValidationRun;

        ControlValidationRule::query()
            ->where('enabled', true)
            ->where(fn ($query) => $query->where('source_id', $source->getKey())->orWhereNull('source_id'))
            ->orderBy('id')
            ->each(fn (ControlValidationRule $rule) => $this->validateRule($rule, $run, $source));

        return $run;
    }

    public function validateRule(
        ControlValidationRule $rule,
        ?ValidationRun $run = null,
        ?EvidenceSource $onlySource = null,
    ): ValidationRun {
        $run ??= new ValidationRun;

        if (! $rule->isEnabled()) {
            return $run;
        }

        $records = $this->latestRecords($rule, $onlySource);

        if ($records->isEmpty()) {
            $this->writeValidation(
                $rule,
                null,
                ControlStatus::Unknown,
                ['reason' => 'no evidence'],
                $run,
            );

            return $run;
        }

        $definition = is_array($rule->definition) ? $rule->definition : [];

        foreach ($records as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];
            $payload = $this->enricher->enrich($definition, $payload, (string) $record->external_id);

            try {
                $evaluation = $this->evaluator->evaluate($definition, $payload);
            } catch (Throwable $exception) {
                $this->writeValidation(
                    $rule,
                    $record,
                    ControlStatus::Unknown,
                    ['error' => $exception->getMessage()],
                    $run,
                );

                continue;
            }

            $this->writeValidation($rule, $record, $evaluation['status'], $evaluation['result'], $run);
        }

        return $run;
    }

    /**
     * Latest record per asset for this rule, newest collected_at first.
     *
     * @return Collection<int, EvidenceRecord>
     */
    protected function latestRecords(
        ControlValidationRule $rule,
        ?EvidenceSource $onlySource = null,
    ): Collection {
        $evidenceType = data_get($rule->definition, 'match.evidence_type');
        $sourceId = $rule->source_id ?? $onlySource?->getKey();
        $benchmarkSlugs = $this->benchmarkSlugs($rule);

        return EvidenceRecord::query()
            ->when(is_numeric($sourceId), fn ($query) => $query->where('source_id', (int) $sourceId))
            ->when(
                is_string($evidenceType) && $evidenceType !== '',
                // A rule that names an evidence type is a cross-framework mapping:
                // it evaluates every measurement of that type, not only records
                // directly linked to its control.
                fn ($query) => $query->where('evidence_type', $evidenceType),
                fn ($query) => $query->where('control_id', $rule->control_id)
            )
            // A rule may be scoped to a benchmark. Without this, a Windows rule
            // would evaluate a Linux checklist and report the missing control as
            // Unknown, which looks like a gap in the host rather than a rule that
            // does not apply.
            ->when(
                $benchmarkSlugs !== [],
                fn ($query) => $query->whereIn('payload->benchmark->slug', $benchmarkSlugs)
            )
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get()
            // The external id is the connector's stable identity for the unit it
            // measured (host, agent, service, campaign). It does not change when
            // an operator later links the measurement to an Asset row, so using
            // it here keeps a host's pre-register and post-register records from
            // being validated as two different assets.
            ->unique(fn (EvidenceRecord $record) => $record->external_id)
            ->values();
    }

    /**
     * Benchmark slugs a rule is scoped to. Empty means every benchmark.
     *
     * @return list<string>
     */
    protected function benchmarkSlugs(ControlValidationRule $rule): array
    {
        $slugs = data_get($rule->definition, 'match.benchmark_slug');

        if (! is_array($slugs)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn (mixed $slug): string => is_string($slug) ? trim($slug) : '', $slugs),
            fn (string $slug): bool => $slug !== '',
        ));
    }

    /**
     * The worst failing check mapped to this rule's control.
     *
     * A STIG control aggregates many checks with different CAT levels. The
     * finding takes the worst failing one; a record with no per-check facts
     * (or no control mapping) returns null and the rule's severity stands.
     */
    protected function failureSeverity(ControlValidationRule $rule, EvidenceRecord $record): ?EvidenceSeverity
    {
        $rule->loadMissing('control');
        $code = $rule->control?->getAttribute('code');

        if (! is_string($code) || $code === '') {
            return null;
        }

        $checks = data_get($record->payload, 'checks');

        if (! is_array($checks)) {
            return null;
        }

        $rank = 0;
        $worst = null;

        foreach ($checks as $check) {
            if (! is_array($check) || ($check['status'] ?? null) !== 'open') {
                continue;
            }

            $linked = false;

            foreach (is_array($check['ccis'] ?? null) ? $check['ccis'] : [] as $cci) {
                if (in_array($code, $this->ccis->controls((string) $cci), true)) {
                    $linked = true;

                    break;
                }
            }

            if (! $linked) {
                continue;
            }

            $severity = EvidenceSeverity::tryFrom(strtolower(trim((string) ($check['severity'] ?? ''))));

            if ($severity === null) {
                continue;
            }

            $value = match ($severity) {
                EvidenceSeverity::Low => 1,
                EvidenceSeverity::Medium => 2,
                EvidenceSeverity::High => 3,
                EvidenceSeverity::Critical => 4,
            };

            if ($value > $rank) {
                $rank = $value;
                $worst = $severity;
            }
        }

        return $worst;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function writeValidation(
        ControlValidationRule $rule,
        ?EvidenceRecord $record,
        ControlStatus $status,
        array $result,
        ValidationRun $run,
    ): void {
        $assetId = $record?->asset_id;
        // The connector's external id is the stable unit identity. Keep it even
        // when the record is linked to an Asset, so a later register link does
        // not look like a different device in coverage summaries.
        $assetIdentifier = $record?->external_id;

        $previous = ControlValidation::query()
            ->where('rule_id', $rule->getKey())
            ->when(
                $assetId !== null,
                fn ($query) => $query->where('asset_id', $assetId),
                fn ($query) => $query->whereNull('asset_id')->where('asset_identifier', $assetIdentifier)
            )
            ->latest('id')
            ->first();

        $result['previous_status'] = $previous?->status?->value;
        $result['drift'] = $previous !== null && $previous->status !== $status;

        $validation = ControlValidation::create([
            'control_id' => $rule->control_id,
            'source_id' => $record?->source_id ?? $rule->source_id,
            'asset_id' => $assetId,
            'asset_identifier' => $assetIdentifier,
            'evidence_record_id' => $record?->getKey(),
            'rule_id' => $rule->getKey(),
            'rule_version' => $rule->version,
            'status' => $status,
            'result' => $result,
            'evaluated_at' => now(),
        ]);

        $run->record($validation);

        if ($record === null) {
            return;
        }

        if ($status === ControlStatus::Failed) {
            $finding = $this->findings->raise(
                $rule,
                $validation,
                $record,
                $this->failureSeverity($rule, $record),
            );

            $finding->wasRecentlyCreated
                ? $run->findingsOpened++
                : $run->findingsUpdated++;

            return;
        }

        if ($status === ControlStatus::Effective) {
            $run->findingsResolved += $this->findings->resolve($rule, $record);
        }
    }
}
