<?php

namespace App\Services\Assurance;

use App\Models\CanonicalControl;
use App\Services\Scoping\CanonicalOutcomeCoverage;
use Illuminate\Support\Facades\DB;

/**
 * Outcomes that are stronger than the minimum assurance baseline.
 *
 * This is deliberately a narrow, evidence-backed highlight, not a compliance
 * claim. An outcome is shown as beyond baseline only when the latest current
 * validation is Effective, the evidence is fresh, the measurement is automated
 * and the linked control has an enabled validation rule. Signals such as
 * independent sources, cross-framework reach and proactive testing explain why
 * the outcome exceeds a paper-only control.
 */
final class BeyondBaselineReport
{
    /**
     * Evidence types that prove active testing rather than passive collection.
     *
     * @var array<int, string>
     */
    private const TESTED_EVIDENCE_TYPES = [
        'adversary-emulation',
        'awareness-training',
        'backup-verification',
        'behaviour-detection-validation',
        'credential-rotation',
        'detection-coverage',
        'patch-verification',
        'ransomware-posture',
        'security-testing',
    ];

    public function __construct(private readonly CanonicalOutcomeCoverage $coverage) {}

    /**
     * @return array{
     *     framework: string,
     *     outcomes: int,
     *     coverage_percent: float,
     *     counts: array{
     *         beyond_baseline: int,
     *         validated: int,
     *         automated: int,
     *         monitored: int,
     *         multi_source: int,
     *         multi_framework: int,
     *         tested: int
     *     },
     *     entries: array<int, array<string, mixed>>
     * }
     */
    public function forFramework(string $frameworkCode): array
    {
        $rows = $this->coverage->summary($frameworkCode);
        $signals = $this->evidenceSignals(array_column($rows, 'code'));

        $counts = [
            'beyond_baseline' => 0,
            'validated' => 0,
            'automated' => 0,
            'monitored' => 0,
            'multi_source' => 0,
            'multi_framework' => 0,
            'tested' => 0,
        ];

        $entries = [];

        foreach ($rows as $row) {
            $meta = $signals[$row['code']] ?? ['sources' => [], 'types' => []];
            $sources = count($meta['sources']);
            $types = count($meta['types']);
            $frameworks = $row['frameworks'];
            $tested = array_intersect($meta['types'], self::TESTED_EVIDENCE_TYPES) !== [];

            $rowSignals = [];

            if ($row['latest_validation_status'] === 'effective') {
                $rowSignals[] = 'validated';
                $counts['validated']++;
            }

            if ($row['automated']) {
                $rowSignals[] = 'automated';
                $counts['automated']++;
            }

            if ($row['monitored']) {
                $rowSignals[] = 'monitored';
                $counts['monitored']++;
            }

            if ($sources >= 2) {
                $rowSignals[] = 'multi_source';
                $counts['multi_source']++;
            }

            if (count($frameworks) >= 3) {
                $rowSignals[] = 'multi_framework';
                $counts['multi_framework']++;
            }

            if ($tested) {
                $rowSignals[] = 'tested';
                $counts['tested']++;
            }

            $beyond = $row['has_evidence']
                && ! $row['stale']
                && $row['latest_validation_status'] === 'effective'
                && $row['automated']
                && $row['monitored'];

            if (! $beyond) {
                continue;
            }

            $counts['beyond_baseline']++;

            $entries[] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'category' => $row['category'],
                'priority' => $row['priority'],
                'controls' => $row['controls'],
                'policies' => $row['policies'],
                'evidence' => $row['evidence'],
                'validations' => $row['validations'],
                'sources' => $sources,
                'types' => $types,
                'frameworks' => $frameworks,
                'framework_count' => count($frameworks),
                'latest_evidence_at' => $row['latest_evidence_at'],
                'latest_validation_at' => $row['latest_validation_at'],
                'best_confidence' => $row['best_confidence'],
                'confidence_basis' => $row['confidence_basis'],
                'signals' => $rowSignals,
                'signal_count' => count($rowSignals),
            ];
        }

        usort(
            $entries,
            static fn (array $left, array $right): int => [
                $right['signal_count'],
                $left['priority'],
                $left['code'],
            ] <=> [
                $left['signal_count'],
                $right['priority'],
                $right['code'],
            ],
        );

        $total = count($rows);

        return [
            'framework' => $frameworkCode,
            'outcomes' => $total,
            'coverage_percent' => $total > 0
                ? round($counts['beyond_baseline'] / $total * 100, 1)
                : 0.0,
            'counts' => $counts,
            'entries' => $entries,
        ];
    }

    /**
     * Distinct evidence sources and types that support each outcome.
     *
     * @param  array<int, string>  $codes
     * @return array<string, array{sources: array<int, int>, types: array<int, string>}>
     */
    private function evidenceSignals(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $idsByCode = CanonicalControl::query()
            ->whereIn('code', $codes)
            ->pluck('id', 'code');

        if ($idsByCode->isEmpty()) {
            return [];
        }

        $records = DB::table('evidence_records as record')
            ->join('control_canonical_outcome as link', 'link.control_id', '=', 'record.control_id')
            ->join('controls as control', 'control.id', '=', 'record.control_id')
            ->whereIn('link.canonical_control_id', $idsByCode->values()->all())
            ->whereNull('control.deleted_at')
            ->select('link.canonical_control_id', 'record.source_id', 'record.evidence_type')
            ->distinct()
            ->get();

        $grouped = [];

        foreach ($records as $record) {
            $id = (int) $record->canonical_control_id;
            $grouped[$id] ??= ['sources' => [], 'types' => []];

            if ($record->source_id !== null) {
                $grouped[$id]['sources'][(int) $record->source_id] = true;
            }

            $type = trim((string) $record->evidence_type);

            if ($type !== '') {
                $grouped[$id]['types'][$type] = true;
            }
        }

        $byCode = [];

        foreach ($idsByCode as $code => $id) {
            $meta = $grouped[(int) $id] ?? ['sources' => [], 'types' => []];
            $byCode[(string) $code] = [
                'sources' => array_map('intval', array_keys($meta['sources'])),
                'types' => array_map('strval', array_keys($meta['types'])),
            ];
        }

        return $byCode;
    }
}
