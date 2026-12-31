<?php

namespace App\Services\Detection;

use App\Models\EvidenceRecord;
use Carbon\CarbonInterface;

/**
 * Compute the behavioural detection measurement programme from the latest
 * behaviour-detection-validation snapshot per external id (ADR 0081).
 *
 * Detection, investigation and response are reported separately. Missing
 * assessments produce null rates and visible data gaps, never zero. The BDI
 * composite is only calculated when all four components have a population.
 */
final class BehaviouralDetectionMetrics
{
    public const EVIDENCE_TYPE = 'behaviour-detection-validation';

    public const SCHEMA = 'opengrc.behaviour-detection-validation/v1';

    /** @var array<int, string> */
    public const CONTEXT_DIMENSIONS = ['identity', 'asset', 'process', 'network'];

    /**
     * @return array<string, mixed>
     */
    public function calculate(): array
    {
        $ranked = EvidenceRecord::query()
            ->select('id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY external_id ORDER BY collected_at DESC, id DESC) as latest_rank')
            ->where('evidence_type', self::EVIDENCE_TYPE);

        $latestIds = EvidenceRecord::query()
            ->fromSub($ranked, 'ranked_evidence')
            ->where('latest_rank', 1)
            ->pluck('id');

        $records = EvidenceRecord::query()
            ->whereIn('id', $latestIds)
            ->orderBy('id')
            ->get();

        $tests = 0;
        $malformed = 0;
        $detected = $partial = $missed = $unknown = 0;
        $observabilityAssessed = $observabilityComplete = 0;
        $contextAssessed = $contextComplete = 0;
        $contextDimensions = array_fill_keys(self::CONTEXT_DIMENSIONS, 0);
        $decisionAssessed = $decisionCorrect = 0;
        $reopenAssessed = $reopened = 0;
        $evidenceAssessed = $evidencePreserved = 0;
        $containmentAttempts = $containmentVerified = $effectiveVerified = 0;
        $recurrenceAssessed = $recurrenceAfterRemediation = 0;
        $containmentTimes = [];
        $latestCollectedAt = null;

        foreach ($records as $record) {
            $payload = $record->payload;

            if (! is_array($payload) || ($payload['schema'] ?? null) !== self::SCHEMA) {
                $malformed++;

                continue;
            }

            $tests++;

            if ($record->collected_at instanceof CarbonInterface
                && ($latestCollectedAt === null || $record->collected_at->gt($latestCollectedAt))) {
                $latestCollectedAt = $record->collected_at;
            }

            $detection = is_array($payload['detection'] ?? null) ? $payload['detection'] : [];
            $result = $detection['result'] ?? 'unknown';

            if ($result === 'detected') {
                $detected++;
            } elseif ($result === 'partial') {
                $partial++;
            } elseif ($result === 'missed') {
                $missed++;
            } else {
                $unknown++;
            }

            $telemetry = is_array($payload['telemetry'] ?? null) ? $payload['telemetry'] : [];
            $expected = $this->strings($telemetry['expectedSources'] ?? []);
            $observed = $this->strings($telemetry['observedSources'] ?? []);

            if ($expected !== []) {
                $observabilityAssessed++;

                if (array_diff($expected, $observed) === []) {
                    $observabilityComplete++;
                }
            }

            $context = is_array($telemetry['context'] ?? null) ? $telemetry['context'] : null;

            if ($context !== null) {
                $contextAssessed++;
                $allComplete = true;

                foreach (self::CONTEXT_DIMENSIONS as $dimension) {
                    $complete = ($context[$dimension] ?? null) === true;

                    if ($complete) {
                        $contextDimensions[$dimension]++;
                    } else {
                        $allComplete = false;
                    }
                }

                if ($allComplete) {
                    $contextComplete++;
                }
            }

            $investigation = is_array($payload['investigation'] ?? null) ? $payload['investigation'] : [];

            if (is_bool($investigation['decisionCorrect'] ?? null)) {
                $decisionAssessed++;

                if ($investigation['decisionCorrect'] === true) {
                    $decisionCorrect++;
                }
            }

            if (is_bool($investigation['reopened'] ?? null)) {
                $reopenAssessed++;

                if ($investigation['reopened'] === true) {
                    $reopened++;
                }
            }

            $response = is_array($payload['response'] ?? null) ? $payload['response'] : [];

            if (($response['containmentAttempted'] ?? null) === true) {
                $containmentAttempts++;
                $verified = ($response['containmentVerified'] ?? null) === true;

                if ($verified) {
                    $containmentVerified++;
                }

                if (($response['containmentResult'] ?? null) === 'effective' && $verified) {
                    $effectiveVerified++;
                }

                $seconds = $response['detectionToContainmentSeconds'] ?? null;

                if ($verified && is_numeric($seconds) && (float) $seconds >= 0) {
                    $containmentTimes[] = (float) $seconds;
                }
            }

            if (is_bool($response['recurrenceAfterRemediation'] ?? null)) {
                $recurrenceAssessed++;

                if ($response['recurrenceAfterRemediation'] === true) {
                    $recurrenceAfterRemediation++;
                }
            }

            $evidence = is_array($payload['evidence'] ?? null) ? $payload['evidence'] : [];

            if (is_bool($evidence['preserved'] ?? null)) {
                $evidenceAssessed++;

                if ($evidence['preserved'] === true) {
                    $evidencePreserved++;
                }
            }
        }

        $finalised = $detected + $partial + $missed;
        $coverage = $this->percent($detected, $finalised);
        $missedRate = $this->percent($missed, $finalised);
        $validationRate = $this->percent($finalised, $tests);
        $observability = $this->percent($observabilityComplete, $observabilityAssessed);
        $decisionAccuracy = $this->percent($decisionCorrect, $decisionAssessed);
        $responseEffectiveness = $this->percent($effectiveVerified, $containmentAttempts);

        $bdiComponents = [
            'observability' => $observability,
            'recognition' => $coverage,
            'investigation' => $decisionAccuracy,
            'response' => $responseEffectiveness,
        ];
        $missingComponents = array_keys(array_filter($bdiComponents, fn (?float $score): bool => $score === null));
        $composite = $missingComponents === []
            ? round(array_sum($bdiComponents) / 4, 1)
            : null;

        return [
            'generated_at' => now()->toIso8601String(),
            'schema' => self::SCHEMA,
            'scope' => [
                'latest_snapshots' => $tests,
                'malformed_records' => $malformed,
                'latest_collected_at' => $latestCollectedAt?->toIso8601String(),
                'statement' => 'Coverage is coverage of tested behaviours and the test period only, not the whole threat landscape.',
            ],
            'detection' => [
                'tested_behaviours' => $tests,
                'finalised_tests' => $finalised,
                'detected' => $detected,
                'partial' => $partial,
                'missed' => $missed,
                'unknown' => $unknown,
                'validated_behavioural_detection_coverage_percent' => $coverage,
                'missed_detection_rate_percent' => $missedRate,
                'detection_validation_rate_percent' => $validationRate,
                'observability' => [
                    'assessed' => $observabilityAssessed,
                    'complete' => $observabilityComplete,
                    'score_percent' => $observability,
                    'missing_expected_sources' => $observabilityAssessed - $observabilityComplete,
                ],
            ],
            'investigation' => [
                'decision_assessed' => $decisionAssessed,
                'decision_correct' => $decisionCorrect,
                'decision_accuracy_percent' => $decisionAccuracy,
                'context_assessed' => $contextAssessed,
                'context_complete' => $contextComplete,
                'context_completeness_percent' => $this->percent($contextComplete, $contextAssessed),
                'context_dimensions' => $contextDimensions,
                'reopen_assessed' => $reopenAssessed,
                'reopened' => $reopened,
                'reopen_rate_percent' => $this->percent($reopened, $reopenAssessed),
                'evidence_assessed' => $evidenceAssessed,
                'evidence_preserved' => $evidencePreserved,
                'evidence_preservation_rate_percent' => $this->percent($evidencePreserved, $evidenceAssessed),
            ],
            'response' => [
                'containment_attempts' => $containmentAttempts,
                'containment_verified' => $containmentVerified,
                'effective_verified' => $effectiveVerified,
                'response_effectiveness_rate_percent' => $responseEffectiveness,
                'containment_verification_rate_percent' => $this->percent($containmentVerified, $containmentAttempts),
                'detection_to_containment_seconds' => [
                    'sample' => count($containmentTimes),
                    'median' => $this->median($containmentTimes),
                    'p90' => $this->p90($containmentTimes),
                ],
                'recurrence_assessed' => $recurrenceAssessed,
                'recurrence_after_remediation' => $recurrenceAfterRemediation,
                'recurrence_after_remediation_rate_percent' => $this->percent($recurrenceAfterRemediation, $recurrenceAssessed),
            ],
            'behavioural_detection_integrity' => [
                'components' => $bdiComponents,
                'composite_percent' => $composite,
                'missing_components' => $missingComponents,
                'validated_industry_standard' => false,
                'note' => 'Proposed internal indicator; unweighted average only when all four components have a population. Report components and denominators beside it.',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function strings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $items[trim($item)] = true;
            }
        }

        return array_keys($items);
    }

    private function percent(int $numerator, int $denominator): ?float
    {
        return $denominator > 0
            ? round($numerator / $denominator * 100, 1)
            : null;
    }

    /**
     * @param  array<int, float>  $values
     */
    private function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        if ($count % 2 === 1) {
            return round($values[$middle], 1);
        }

        return round(($values[$middle - 1] + $values[$middle]) / 2, 1);
    }

    /**
     * @param  array<int, float>  $values
     */
    private function p90(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $index = (int) ceil(0.9 * count($values)) - 1;

        return round($values[max(0, min(count($values) - 1, $index))], 1);
    }
}
