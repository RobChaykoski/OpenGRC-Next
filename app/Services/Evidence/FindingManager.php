<?php

namespace App\Services\Evidence;

use App\Enums\EvidenceSeverity;
use App\Enums\FindingSource;
use App\Enums\FindingStatus;
use App\Models\Asset;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use App\Models\Finding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turn failed validations into one finding per rule and asset.
 *
 * A repeat failure updates the open finding instead of creating a second one.
 * A passing validation only resolves the finding for the same asset; other
 * hosts covered by the same rule stay open.
 */
class FindingManager
{
    public function __construct(
        protected EvidenceIngestor $ingestor,
    ) {}

    public function raise(
        ControlValidationRule $rule,
        ControlValidation $validation,
        EvidenceRecord $record,
        ?EvidenceSeverity $severity = null,
    ): Finding {
        $key = $this->dedupeKey($rule, $record);
        // A failing check can be more severe than the control's default rule
        // severity. The caller may pass the worst failing check severity; a
        // caller that cannot derive one keeps the rule's severity.
        $severity ??= $rule->severity;

        return DB::transaction(function () use ($rule, $validation, $record, $key, $severity): Finding {
            $finding = Finding::query()
                ->open()
                ->where('dedupe_key', $key)
                ->lockForUpdate()
                ->first();

            if ($finding instanceof Finding) {
                $finding->forceFill([
                    'title' => $this->title($rule, $record),
                    'severity' => $severity,
                    'asset_id' => $this->assetId($record) ?? $finding->asset_id,
                    'description' => $this->describe($validation),
                    'last_seen_at' => now(),
                    'occurrences' => $finding->occurrences + 1,
                ])->save();

                return $finding;
            }

            return Finding::create([
                'title' => $this->title($rule, $record),
                'description' => $this->describe($validation),
                'severity' => $severity,
                'status' => FindingStatus::Open,
                'source' => FindingSource::Automated,
                'control_id' => $rule->control_id,
                'asset_id' => $this->assetId($record),
                'evidence_source_id' => $record->source_id,
                'rule_id' => $rule->getKey(),
                'owner_id' => $this->ownerId($rule, $record),
                'dedupe_key' => $key,
                'occurrences' => 1,
                'identified_at' => now(),
                'last_seen_at' => now(),
                'due_at' => $this->dueAt($severity),
            ]);
        });
    }

    /**
     * Resolve open findings for this rule and asset after a passing check.
     *
     * @return int number of findings resolved
     */
    public function resolve(ControlValidationRule $rule, EvidenceRecord $record): int
    {
        $key = $this->dedupeKey($rule, $record);

        return Finding::query()
            ->open()
            ->where('dedupe_key', $key)
            ->get()
            ->each(fn (Finding $finding) => $finding->resolve(
                'Resolved automatically: the latest validation passed.'
            ))
            ->count();
    }

    /**
     * A finding is about a rule applied to one asset. Two sources reporting on
     * the same asset must not collapse into one finding.
     */
    protected function dedupeKey(ControlValidationRule $rule, EvidenceRecord $record): string
    {
        return hash('sha256', implode('|', [
            'rule:'.$rule->getKey(),
            'source:'.$record->source_id,
            // The external id is stable across asset linkage. Keying on asset_id
            // would open a second finding the day an operator registers the host.
            'asset:'.$record->external_id,
        ]));
    }

    protected function title(ControlValidationRule $rule, EvidenceRecord $record): string
    {
        $rule->loadMissing('control');

        $controlCode = $rule->control?->getAttribute('code');
        $prefix = is_string($controlCode) && $controlCode !== '' ? "{$controlCode}: " : '';

        $host = $this->asset($record)?->getAttribute('name')
            ?? data_get($record->payload, 'agent.name')
            ?? data_get($record->payload, 'host.friendlyName')
            ?? data_get($record->payload, 'host.hostname')
            ?? data_get($record->payload, 'host.name')
            ?? ($record->evidence_type === 'patch-policy' ? 'PatchMon patch policies' : $record->external_id);

        return "{$prefix}{$host} {$this->evidenceLabel($record->evidence_type)} check failed";
    }

    protected function evidenceLabel(?string $type): string
    {
        return match ((string) $type) {
            'sca-compliance' => 'SCA compliance',
            'patch-compliance' => 'patch compliance',
            'fim-compliance' => 'file integrity monitoring',
            'rootcheck-compliance' => 'rootcheck',
            'posture-inventory' => 'posture inventory',
            'network-posture' => 'network posture',
            'catalog-governance' => 'catalog governance',
            default => str_replace(['-', '_'], ' ', (string) $type) ?: 'evidence',
        };
    }

    protected function describe(ControlValidation $validation): string
    {
        $result = $validation->result;
        $checks = is_array($result) && is_array($result['checks'] ?? null) ? $result['checks'] : [];

        $lines = [];

        foreach ($checks as $check) {
            if (! is_array($check) || ($check['result'] ?? null) !== 'failed') {
                continue;
            }

            $lines[] = sprintf(
                '%s %s %s (actual: %s)',
                (string) ($check['path'] ?? 'value'),
                (string) ($check['op'] ?? 'eq'),
                json_encode($check['expected'] ?? null, JSON_UNESCAPED_SLASHES),
                json_encode($check['actual'] ?? null, JSON_UNESCAPED_SLASHES),
            );
        }

        return $lines === []
            ? 'The latest evidence did not meet the validation rule.'
            : implode(PHP_EOL, $lines);
    }

    protected function ownerId(ControlValidationRule $rule, EvidenceRecord $record): ?int
    {
        $rule->loadMissing('control');

        $controlOwner = $rule->control?->getAttribute('control_owner_id');
        $assetOwner = $this->asset($record)?->getAttribute('assigned_to_user_id');
        $owner = $controlOwner ?? $assetOwner;

        return is_numeric($owner) ? (int) $owner : null;
    }

    /**
     * Resolve the asset for older evidence rows that were ingested before
     * payload identifiers were linked. Evidence records stay immutable; the
     * finding takes the link so old rows are reconciled without rewriting the
     * ledger.
     */
    protected function assetId(EvidenceRecord $record): ?int
    {
        if ($record->asset_id !== null) {
            return (int) $record->asset_id;
        }

        return $this->ingestor->matchAssetId(
            $record->external_id,
            is_array($record->payload) ? $record->payload : [],
        );
    }

    protected function asset(EvidenceRecord $record): ?Asset
    {
        if ($record->asset_id !== null) {
            $record->loadMissing('asset');

            return $record->asset;
        }

        $assetId = $this->assetId($record);

        return $assetId === null ? null : Asset::query()->find($assetId);
    }

    protected function dueAt(EvidenceSeverity $severity): Carbon
    {
        $days = config('evidence.finding_due_days.'.$severity->value, 30);

        return now()->addDays(is_numeric($days) ? (int) $days : 30);
    }
}
