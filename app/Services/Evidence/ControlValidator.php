<?php

namespace App\Services\Evidence;

use App\Enums\AssessmentRunStatus;
use App\Enums\AssessmentTriggerType;
use App\Enums\ControlResultEvidenceRole;
use App\Enums\ControlResultFreshness;
use App\Enums\ControlStatus;
use App\Enums\EvidenceSeverity;
use App\Enums\EvidenceSourceHealth;
use App\Models\AssessmentRun;
use App\Models\Control;
use App\Models\ControlResultEvidence;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Network\NetworkBaselineEnricher;
use App\Services\Stig\CciMap;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Evaluate validation rules against the latest evidence per asset.
 *
 * One validation row is written per rule and asset. A rule that covers a fleet
 * therefore reports the failing host, not the last host that happened to send
 * data. Every public entry point creates an AssessmentRun so the scope,
 * evidence manifest and rule bundle remain reproducible (ADR 0072).
 */
class ControlValidator
{
    public const ENGINE_VERSION = 'opengrc-evidence-engine/1';

    public function __construct(
        protected ValidationRuleEvaluator $evaluator,
        protected FindingManager $findings,
        protected NetworkBaselineEnricher $enricher,
        protected CciMap $ccis,
    ) {}

    public function validateAll(): ValidationRun
    {
        $run = $this->startRun('all', ['scope' => 'all']);

        try {
            ControlValidationRule::query()
                ->where('enabled', true)
                ->orderBy('id')
                ->each(fn (ControlValidationRule $rule) => $this->validateRule($rule, $run));

            $this->finishRun($run);
        } catch (Throwable $exception) {
            $this->failRun($run, $exception);

            throw $exception;
        }

        return $run;
    }

    public function validateControl(Control $control): ValidationRun
    {
        $run = $this->startRun('control', ['control_id' => $control->getKey()]);

        try {
            ControlValidationRule::query()
                ->where('control_id', $control->getKey())
                ->where('enabled', true)
                ->orderBy('id')
                ->each(fn (ControlValidationRule $rule) => $this->validateRule($rule, $run));

            $this->finishRun($run);
        } catch (Throwable $exception) {
            $this->failRun($run, $exception);

            throw $exception;
        }

        return $run;
    }

    public function validateSource(EvidenceSource $source): ValidationRun
    {
        $run = $this->startRun('source', ['source_id' => $source->getKey(), 'source_name' => $source->name]);

        try {
            ControlValidationRule::query()
                ->where('enabled', true)
                ->where(fn ($query) => $query->where('source_id', $source->getKey())->orWhereNull('source_id'))
                ->orderBy('id')
                ->each(fn (ControlValidationRule $rule) => $this->validateRule($rule, $run, $source));

            $this->finishRun($run);
        } catch (Throwable $exception) {
            $this->failRun($run, $exception);

            throw $exception;
        }

        return $run;
    }

    public function validateRule(
        ControlValidationRule $rule,
        ?ValidationRun $run = null,
        ?EvidenceSource $onlySource = null,
    ): ValidationRun {
        if (! $rule->isEnabled()) {
            return $run ?? new ValidationRun;
        }

        $ownsRun = $run === null;

        if ($ownsRun) {
            $run = $this->startRun('rule', [
                'rule_id' => $rule->getKey(),
                'control_id' => $rule->control_id,
                'source_id' => $rule->source_id ?? $onlySource?->getKey(),
            ]);
        }

        try {
            $records = $this->latestRecords($rule, $onlySource);

            if ($records->isEmpty()) {
                $this->writeValidation(
                    $rule,
                    null,
                    ControlStatus::Unknown,
                    ['reason' => 'no evidence'],
                    $run,
                );

                if ($ownsRun) {
                    $this->finishRun($run);
                }

                return $run;
            }

            $definition = is_array($rule->definition) ? $rule->definition : [];

            foreach ($records as $record) {
                if ($this->sourceIsStale($record->source)) {
                    $health = $record->source?->health_status ?? EvidenceSourceHealth::Unknown;
                    $reason = $health === EvidenceSourceHealth::Unhealthy ? 'source unhealthy' : 'source stale';

                    $this->writeValidation(
                        $rule,
                        $record,
                        ControlStatus::Unknown,
                        ['reason' => $reason, 'source_health' => $health->value],
                        $run,
                    );

                    continue;
                }

                $payload = is_array($record->payload) ? $record->payload : [];
                $payload = $this->enricher->enrich($definition, $payload, (string) $record->external_id);
                // Age fields in a stored payload are a snapshot from capture time.
                // The same measurement is reused while it is a duplicate, so the
                // rule must evaluate the record's age now, not the age it had
                // when it was first ingested. Keep the payload immutable and
                // compute the age fields on the evaluation copy only.
                $payload = $this->withCurrentAges($payload, $record);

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

            if ($ownsRun) {
                $this->finishRun($run);
            }
        } catch (Throwable $exception) {
            if ($ownsRun) {
                $this->failRun($run, $exception);
            }

            throw $exception;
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

        // The external id is the connector's stable identity for the unit it
        // measured (host, agent, service, campaign). It does not change when
        // an operator later links the measurement to an Asset row, so using
        // it here keeps a host's pre-register and post-register records from
        // being validated as two different assets. Resolve the latest row per
        // external id in SQL so validation does not load every historical
        // measurement into PHP as the evidence ledger grows.
        $ranked = EvidenceRecord::query()
            ->select('id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY external_id ORDER BY collected_at DESC, id DESC) as latest_rank')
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
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('evidence_retirements')
                    ->whereColumn('evidence_retirements.source_id', 'evidence_records.source_id')
                    ->whereColumn('evidence_retirements.external_id', 'evidence_records.external_id');
            });

        $latestIds = EvidenceRecord::query()
            ->fromSub($ranked, 'ranked_evidence')
            ->where('latest_rank', 1)
            ->pluck('id');

        return EvidenceRecord::query()
            ->with('source')
            ->whereIn('id', $latestIds)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function withCurrentAges(array $payload, EvidenceRecord $record): array
    {
        $collectedAt = $record->collected_at;

        if ($collectedAt === null) {
            return $payload;
        }

        $ageDays = max(0, (int) floor((now()->getTimestamp() - $collectedAt->getTimestamp()) / 86400));
        $payload['evidenceAgeDays'] = $ageDays;

        // Preserve the established rule paths but evaluate them against the
        // record's collected_at rather than the frozen capture-time value.
        foreach (['reportAgeDays', 'scanAgeDays'] as $field) {
            if (array_key_exists($field, $payload)) {
                $payload[$field] = $ageDays;
            }
        }

        return $payload;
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

        if ($record !== null && ! array_key_exists('source_health', $result)) {
            $result['source_health'] = $record->source?->health_status?->value;
        }

        $freshness = $this->freshnessFor($record);

        $validation = ControlValidation::create([
            'control_id' => $rule->control_id,
            'source_id' => $record?->source_id ?? $rule->source_id,
            'asset_id' => $assetId,
            'asset_identifier' => $assetIdentifier,
            'evidence_record_id' => $record?->getKey(),
            'assessment_run_id' => $run->assessment?->getKey(),
            'rule_id' => $rule->getKey(),
            'rule_version' => $rule->version,
            'status' => $status,
            'freshness_status' => $freshness,
            'result' => $result,
            'evaluated_at' => now(),
        ]);

        if ($record !== null) {
            $role = in_array($status, [ControlStatus::Effective, ControlStatus::Failed], true)
                ? ControlResultEvidenceRole::Supports
                : ControlResultEvidenceRole::Context;

            ControlResultEvidence::query()->firstOrCreate(
                [
                    'control_validation_id' => $validation->getKey(),
                    'evidence_record_id' => $record->getKey(),
                    'role' => $role->value,
                ],
                [
                    'rationale' => $role === ControlResultEvidenceRole::Supports
                        ? 'Evaluated by rule version '.$rule->version.'.'
                        : 'Recorded as context because the rule could not reach a passing or failing conclusion.',
                ],
            );
        }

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

    /**
     * @param  array<string, mixed>  $scope
     */
    protected function startRun(string $profile, array $scope): ValidationRun
    {
        $user = null;

        try {
            $user = Auth::user();
        } catch (Throwable) {
            // A console command may run before a request/session context exists.
        }

        $assessment = AssessmentRun::create([
            'profile' => $profile,
            'scope' => $scope,
            'started_at' => now(),
            'engine_version' => self::ENGINE_VERSION,
            'execution_status' => AssessmentRunStatus::Running,
            'trigger_type' => AssessmentTriggerType::Manual,
            'initiated_by_type' => $user ? $user::class : null,
            'initiated_by_id' => $user?->getKey(),
        ]);

        return new ValidationRun($assessment);
    }

    protected function finishRun(
        ValidationRun $run,
        ?AssessmentRunStatus $status = null,
        ?string $error = null,
    ): void {
        $assessment = $run->assessment;

        if (! $assessment instanceof AssessmentRun) {
            return;
        }

        $validations = $assessment->validations()
            ->with('evidenceRecord')
            ->orderBy('id')
            ->get();

        $cutoff = $validations
            ->map(fn (ControlValidation $validation) => $validation->evidenceRecord?->collected_at)
            ->filter()
            ->sortByDesc(fn ($date) => $date->getTimestamp())
            ->first();

        $manifest = $validations
            ->map(fn (ControlValidation $validation) => [
                'rule_id' => $validation->rule_id,
                'rule_version' => $validation->rule_version,
                'control_id' => $validation->control_id,
                'evidence_record_id' => $validation->evidence_record_id,
                'evidence_sha256' => $validation->evidenceRecord?->payload_sha256,
                'evidence_collected_at' => $validation->evidenceRecord?->collected_at?->utc()->toIso8601ZuluString(),
            ])
            ->sortBy(fn (array $row): string => implode('|', [
                (string) $row['rule_id'],
                (string) ($row['evidence_record_id'] ?? ''),
                (string) $row['rule_version'],
            ]))
            ->values()
            ->all();

        $rules = $validations
            ->map(fn (ControlValidation $validation): string => $validation->rule_id.':'.$validation->rule_version)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $status ??= $validations->contains(
            fn (ControlValidation $validation): bool => filled(data_get($validation->result, 'error'))
        )
            ? AssessmentRunStatus::Partial
            : AssessmentRunStatus::Completed;

        $assessment->forceFill([
            'completed_at' => now(),
            'execution_status' => $status,
            'evidence_cutoff_at' => $cutoff,
            'input_manifest_hash' => hash(
                'sha256',
                json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            ),
            'policy_bundle_version' => $rules === []
                ? null
                : 'sha256:'.hash('sha256', implode('|', $rules)),
            'error' => $error === null ? null : mb_substr($error, 0, 2000),
        ])->save();
    }

    protected function failRun(ValidationRun $run, Throwable $exception): void
    {
        $this->finishRun($run, AssessmentRunStatus::Failed, $exception->getMessage());
    }

    protected function sourceIsStale(?EvidenceSource $source): bool
    {
        if (! $source instanceof EvidenceSource) {
            return false;
        }

        if ($source->health_status === EvidenceSourceHealth::Unhealthy) {
            return true;
        }

        $lastSuccess = $source->last_successful_at;

        if ($lastSuccess === null) {
            return false;
        }

        $days = (int) config('evidence.stale_after_days', 7);

        return $days > 0 && $lastSuccess->lt(now()->subDays($days));
    }

    protected function freshnessFor(?EvidenceRecord $record): ControlResultFreshness
    {
        if (! $record instanceof EvidenceRecord || $record->collected_at === null) {
            return ControlResultFreshness::Unknown;
        }

        if ($this->sourceIsStale($record->source)) {
            return ControlResultFreshness::Stale;
        }

        $days = (int) config('evidence.stale_after_days', 7);

        if ($days > 0 && $record->collected_at->lt(now()->subDays($days))) {
            return ControlResultFreshness::Stale;
        }

        return ControlResultFreshness::Fresh;
    }
}
