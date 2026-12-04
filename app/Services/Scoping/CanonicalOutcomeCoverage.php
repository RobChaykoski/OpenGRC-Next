<?php

namespace App\Services\Scoping;

use App\Enums\EvidenceSourceType;
use App\Models\CanonicalControl;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What actually supports each canonical outcome.
 *
 * Controls are linked explicitly (ADR 0013). Policies count when they are linked
 * directly or when they are attached to a linked control, deduplicated per
 * outcome. Evidence counts when its control is linked: evidence itself is never
 * re-pointed, so the ledger stays append-only (ADR 0014).
 *
 * Confidence is derived, never typed in: documentation 20, manual upload 50,
 * API-collected 80, validation result 100. The best available basis wins.
 */
final class CanonicalOutcomeCoverage
{
    /**
     * @return array<int, array{
     *     code: string,
     *     name: string,
     *     category: string|null,
     *     priority: int,
     *     frameworks: array<int, string>,
     *     controls: int,
     *     policies: int,
     *     evidence: int,
     *     validations: int,
     *     latest_evidence_at: string|null,
     *     latest_validation_at: string|null,
     *     latest_validation_status: string|null,
     *     has_evidence: bool,
     *     stale: bool,
     *     expected_interval_days: int|null,
     *     monitored: bool,
     *     automated: bool,
     *     best_confidence: int,
     *     confidence_basis: string
     * }>
     */
    public function summary(?string $frameworkCode = null): array
    {
        $outcomes = CanonicalControl::query()
            ->with('frameworks:id,code')
            ->when(
                $frameworkCode,
                fn ($query) => $query->whereHas(
                    'frameworks',
                    fn ($framework) => $framework->where('code', $frameworkCode)
                )
            )
            ->orderBy('code')
            ->get();

        if ($outcomes->isEmpty()) {
            return [];
        }

        $ids = $outcomes->modelKeys();

        $controls = DB::table('control_canonical_outcome as link')
            ->join('controls as control', 'control.id', '=', 'link.control_id')
            ->whereIn('link.canonical_control_id', $ids)
            ->whereNull('control.deleted_at')
            ->select('link.canonical_control_id', DB::raw('count(distinct link.control_id) as aggregate'))
            ->groupBy('link.canonical_control_id')
            ->pluck('aggregate', 'canonical_control_id');

        $policies = $this->policiesByOutcome($ids);

        $evidence = DB::table('evidence_records as record')
            ->join('control_canonical_outcome as link', 'link.control_id', '=', 'record.control_id')
            ->join('controls as control', 'control.id', '=', 'record.control_id')
            ->whereIn('link.canonical_control_id', $ids)
            ->whereNull('control.deleted_at')
            ->select(
                'link.canonical_control_id',
                DB::raw('count(distinct record.id) as aggregate'),
                DB::raw('max(record.collected_at) as latest')
            )
            ->groupBy('link.canonical_control_id')
            ->get()
            ->keyBy('canonical_control_id');

        $machineEvidence = $this->machineEvidenceByOutcome($ids);

        $validations = $this->validationsByOutcome($ids);

        $monitored = $this->monitoredOutcomeIds($ids);

        return $outcomes
            ->map(function (CanonicalControl $outcome) use ($controls, $policies, $evidence, $machineEvidence, $validations, $monitored): array {
                $id = $outcome->getKey();
                $evidenceRow = $evidence->get($id);
                $validation = $validations[$id] ?? ['count' => 0, 'latest' => null, 'status' => null];

                $evidenceCount = (int) ($evidenceRow->aggregate ?? 0);
                $validationCount = $validation['count'];
                // A rule that ran and found nothing is a result, but not proof
                // the control operates. Only Effective or Failed supports it.
                $hasValidationResult = $validationCount > 0
                    && in_array($validation['status'], ['effective', 'failed'], true);
                $policyCount = count($policies[$id] ?? []);

                $best = 0;
                $basis = 'none';

                if ($policyCount > 0) {
                    $best = 20;
                    $basis = 'documentation';
                }

                if ($evidenceCount > 0) {
                    $best = 50;
                    $basis = 'manual';
                }

                if (isset($machineEvidence[$id])) {
                    $best = 80;
                    $basis = 'api';
                }

                if ($hasValidationResult) {
                    $best = 100;
                    $basis = 'validation';
                }

                $hasEvidence = $evidenceCount > 0 || $hasValidationResult;
                $interval = $this->expectedIntervalDays($outcome->frequency);
                $latestActivity = collect([$evidenceRow->latest ?? null, $validation['latest']])
                    ->filter()
                    ->sort()
                    ->last();

                $stale = $hasEvidence
                    && $interval !== null
                    && $latestActivity !== null
                    && Carbon::parse($latestActivity)->lt(now()->subDays($interval));

                return [
                    'code' => $outcome->code,
                    'name' => $outcome->name,
                    'category' => $outcome->category,
                    'priority' => $outcome->priority,
                    'frameworks' => $outcome->frameworks->pluck('code')->all(),
                    'controls' => (int) ($controls[$id] ?? 0),
                    'policies' => $policyCount,
                    'evidence' => $evidenceCount,
                    'validations' => $validationCount,
                    'latest_evidence_at' => $evidenceRow->latest ?? null,
                    'latest_validation_at' => $validation['latest'],
                    'latest_validation_status' => $validation['status'],
                    'has_evidence' => $hasEvidence,
                    'stale' => $stale,
                    'expected_interval_days' => $interval,
                    'monitored' => isset($monitored[$id]),
                    'automated' => in_array($basis, ['api', 'validation'], true),
                    'best_confidence' => $best,
                    'confidence_basis' => $basis,
                ];
            })
            ->all();
    }

    /**
     * Worst current validation per outcome.
     *
     * A rule writes one result per device, and a control can have several
     * rules. Taking the latest row per outcome would let a passing device hide
     * a failing one, and a rule version change would leave old results in the
     * summary. So: keep the latest result per (rule, device), ignore results
     * from disabled rule versions, and report the worst remaining state.
     *
     * Device identity is the connector's external id when present, falling
     * back to the asset id for rows written before that identity was stored.
     * Once a rule has external-identity rows, its legacy asset-only rows are
     * superseded rather than counted a second time.
     *
     * @param  array<int, int>  $outcomeIds
     * @return array<int, array{count: int, latest: string|null, status: string|null}>
     */
    private function validationsByOutcome(array $outcomeIds): array
    {
        $rows = DB::table('control_validations as validation')
            ->join('control_canonical_outcome as link', 'link.control_id', '=', 'validation.control_id')
            ->join('controls as control', 'control.id', '=', 'validation.control_id')
            ->leftJoin('control_validation_rules as rule', 'rule.id', '=', 'validation.rule_id')
            ->whereIn('link.canonical_control_id', $outcomeIds)
            ->whereNull('control.deleted_at')
            // A replaced rule version is history. Only the enabled version is
            // the current monitoring result; manual validations have no rule.
            ->where(fn ($query) => $query->whereNull('validation.rule_id')->orWhere('rule.enabled', true))
            ->select(
                'link.canonical_control_id',
                'validation.id',
                'validation.rule_id',
                'validation.asset_id',
                'validation.asset_identifier',
                'validation.status',
                'validation.evaluated_at'
            )
            ->orderBy('validation.evaluated_at')
            ->orderBy('validation.id')
            ->get();

        $grouped = [];

        foreach ($rows as $row) {
            $outcomeId = (int) $row->canonical_control_id;
            $latest = is_string($row->evaluated_at) ? $row->evaluated_at : null;

            $grouped[$outcomeId] ??= [
                'latest' => null,
                'units' => [],
                'global' => [],
            ];

            if ($latest !== null && ($grouped[$outcomeId]['latest'] === null || $latest > $grouped[$outcomeId]['latest'])) {
                $grouped[$outcomeId]['latest'] = $latest;
            }

            $rule = $row->rule_id === null ? 'manual' : 'rule:'.$row->rule_id;
            $external = is_string($row->asset_identifier) && trim($row->asset_identifier) !== ''
                ? 'external:'.$row->asset_identifier
                : null;
            $identity = $external
                ?? ($row->asset_id !== null ? 'asset:'.$row->asset_id : null);

            if ($identity === null) {
                // A control-level result (including "no evidence"). Its latest
                // value is kept, but it never outvotes a device result.
                $grouped[$outcomeId]['global'][$rule] = (string) $row->status;

                continue;
            }

            $grouped[$outcomeId]['units'][$rule][$identity] = (string) $row->status;
        }

        $summary = [];

        foreach ($grouped as $outcomeId => $group) {
            $statuses = [];

            foreach ($group['units'] as $rule => $units) {
                if ($this->hasExternalIdentity($units)) {
                    $units = array_filter(
                        $units,
                        fn (string $key): bool => str_starts_with($key, 'external:'),
                        ARRAY_FILTER_USE_KEY,
                    );
                }

                // The query is ordered, so the map holds the latest value per
                // identity. Every device that reported is one unit.
                foreach ($units as $status) {
                    $statuses[] = $status;
                }
            }

            foreach ($group['global'] as $rule => $status) {
                // A rule with device results is represented by those results;
                // its older "no evidence" placeholder is not a second unit.
                if (! isset($group['units'][$rule])) {
                    $statuses[] = $status;
                }
            }

            $summary[$outcomeId] = [
                'count' => count($statuses),
                'latest' => $group['latest'],
                'status' => $this->worstStatus($statuses),
            ];
        }

        return $summary;
    }

    /**
     * @param  array<string, string>  $units
     */
    private function hasExternalIdentity(array $units): bool
    {
        foreach (array_keys($units) as $key) {
            if (str_starts_with((string) $key, 'external:')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Failed outranks Unknown, which outranks Effective. A control is only
     * Effective when every current unit is Effective.
     *
     * @param  array<int, string>  $statuses
     */
    private function worstStatus(array $statuses): ?string
    {
        if ($statuses === []) {
            return null;
        }

        $rank = ['effective' => 1, 'unknown' => 2, 'failed' => 3];
        $worst = 'effective';

        foreach ($statuses as $status) {
            if (($rank[$status] ?? 0) > ($rank[$worst] ?? 0)) {
                $worst = $status;
            }
        }

        return $worst;
    }

    /**
     * How long evidence for this outcome is expected to stay current. `as needed`
     * and unknown frequencies never go stale automatically.
     */
    private function expectedIntervalDays(?string $frequency): ?int
    {
        return match ($frequency) {
            'continuous' => 7,
            'daily' => 2,
            'weekly' => 14,
            'monthly' => 62,
            'quarterly' => 125,
            'annual' => 400,
            'as needed', null => null,
            default => 400,
        };
    }

    /**
     * Outcomes with at least one measurement from a connector or the ingestion
     * API. An `Other` source is manual unless the record carries a client_id,
     * which discovery snapshots do.
     *
     * @param  array<int, int>  $outcomeIds
     * @return array<int, int>
     */
    private function machineEvidenceByOutcome(array $outcomeIds): array
    {
        $machineSources = collect(EvidenceSourceType::cases())
            ->reject(fn (EvidenceSourceType $type): bool => $type === EvidenceSourceType::Other)
            ->map(fn (EvidenceSourceType $type): string => $type->value)
            ->all();

        /** @var array<int, int> $ids */
        $ids = DB::table('evidence_records as record')
            ->leftJoin('evidence_sources as source', 'source.id', '=', 'record.source_id')
            ->join('control_canonical_outcome as link', 'link.control_id', '=', 'record.control_id')
            ->join('controls as control', 'control.id', '=', 'record.control_id')
            ->whereIn('link.canonical_control_id', $outcomeIds)
            ->whereNull('control.deleted_at')
            ->where(function ($query) use ($machineSources): void {
                $query->whereNotNull('record.client_id')
                    ->orWhereIn('source.type', $machineSources);
            })
            ->distinct()
            ->pluck('link.canonical_control_id')
            ->all();

        return array_fill_keys($ids, 1);
    }

    /**
     * Outcomes with at least one enabled validation rule on a linked control.
     *
     * @param  array<int, int>  $outcomeIds
     * @return array<int, int>
     */
    private function monitoredOutcomeIds(array $outcomeIds): array
    {
        /** @var array<int, int> $ids */
        $ids = DB::table('control_validation_rules as rule')
            ->join('control_canonical_outcome as link', 'link.control_id', '=', 'rule.control_id')
            ->join('controls as control', 'control.id', '=', 'rule.control_id')
            ->where('rule.enabled', true)
            ->whereIn('link.canonical_control_id', $outcomeIds)
            ->whereNull('control.deleted_at')
            ->distinct()
            ->pluck('link.canonical_control_id')
            ->all();

        return array_fill_keys($ids, 1);
    }

    /**
     * Policy IDs per outcome, from direct links and from linked controls,
     * deduplicated so a policy counted twice is still one policy.
     *
     * @param  array<int, int>  $outcomeIds
     * @return array<int, array<int, int>>
     */
    private function policiesByOutcome(array $outcomeIds): array
    {
        $direct = DB::table('policy_canonical_outcome as link')
            ->join('policies as policy', 'policy.id', '=', 'link.policy_id')
            ->whereIn('link.canonical_control_id', $outcomeIds)
            ->whereNull('policy.deleted_at')
            ->select('link.canonical_control_id', 'policy.id')
            ->distinct()
            ->get();

        $viaControls = DB::table('control_policy as link')
            ->join('control_canonical_outcome as outcome', 'outcome.control_id', '=', 'link.control_id')
            ->join('policies as policy', 'policy.id', '=', 'link.policy_id')
            ->join('controls as control', 'control.id', '=', 'link.control_id')
            ->whereIn('outcome.canonical_control_id', $outcomeIds)
            ->whereNull('policy.deleted_at')
            ->whereNull('control.deleted_at')
            ->select('outcome.canonical_control_id', 'policy.id')
            ->distinct()
            ->get();

        $grouped = [];

        foreach ($direct->concat($viaControls) as $row) {
            $grouped[$row->canonical_control_id][$row->id] = (int) $row->id;
        }

        return $grouped;
    }
}
