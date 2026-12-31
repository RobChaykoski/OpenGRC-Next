<?php

namespace App\Console\Commands;

use App\Services\Detection\BehaviouralDetectionMetrics;
use Illuminate\Console\Command;

class ShowBehaviouralDetectionMetrics extends Command
{
    protected $signature = 'opengrc:detection:metrics
                            {--json : Emit the metrics as JSON}';

    protected $description = 'Report behavioural detection, investigation and response efficacy (ADR 0081)';

    public function handle(BehaviouralDetectionMetrics $metrics): int
    {
        $report = $metrics->calculate();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $detection = $report['detection'];
        $observability = $detection['observability'];
        $investigation = $report['investigation'];
        $response = $report['response'];
        $bdi = $report['behavioural_detection_integrity'];

        $this->info('Behavioural detection measurement (ADR 0081)');
        $this->line('Scope: '.$report['scope']['latest_snapshots'].' latest test snapshot(s); coverage is of tested behaviours only.');

        $this->table(
            ['Detection measure', 'Value'],
            [
                ['Tested behaviours', $detection['tested_behaviours']],
                ['Finalised tests (detected/partial/missed)', $detection['finalised_tests']],
                ['Detected / partial / missed / unknown', sprintf(
                    '%d / %d / %d / %d',
                    $detection['detected'],
                    $detection['partial'],
                    $detection['missed'],
                    $detection['unknown'],
                )],
                ['Validated behavioural detection coverage', $this->formatPercent($detection['validated_behavioural_detection_coverage_percent'])],
                ['Missed detection rate', $this->formatPercent($detection['missed_detection_rate_percent'])],
                ['Detection validation rate', $this->formatPercent($detection['detection_validation_rate_percent'])],
                ['Observability (expected telemetry available)', $this->formatRatio($observability['complete'], $observability['assessed'], $observability['score_percent'])],
            ]
        );

        $this->table(
            ['Investigation measure', 'Value'],
            [
                ['Decision accuracy', $this->formatRatio($investigation['decision_correct'], $investigation['decision_assessed'], $investigation['decision_accuracy_percent'])],
                ['Detection context completeness', $this->formatRatio($investigation['context_complete'], $investigation['context_assessed'], $investigation['context_completeness_percent'])],
                ['Context dimensions (identity/asset/process/network)', collect($investigation['context_dimensions'])->implode(' / ')],
                ['Reopen rate', $this->formatRatio($investigation['reopened'], $investigation['reopen_assessed'], $investigation['reopen_rate_percent'])],
                ['Evidence preservation', $this->formatRatio($investigation['evidence_preserved'], $investigation['evidence_assessed'], $investigation['evidence_preservation_rate_percent'])],
            ]
        );

        $timing = $response['detection_to_containment_seconds'];

        $this->table(
            ['Response measure', 'Value'],
            [
                ['Containment attempts', $response['containment_attempts']],
                ['Verified effective containment', $this->formatRatio($response['effective_verified'], $response['containment_attempts'], $response['response_effectiveness_rate_percent'])],
                ['Containment verification', $this->formatRatio($response['containment_verified'], $response['containment_attempts'], $response['containment_verification_rate_percent'])],
                ['Detection-to-containment seconds (median / p90)', sprintf(
                    '%s / %s (n=%d)',
                    $timing['median'] === null ? 'Unknown' : (string) $timing['median'],
                    $timing['p90'] === null ? 'Unknown' : (string) $timing['p90'],
                    $timing['sample'],
                )],
                ['Recurrence after remediation', $this->formatRatio($response['recurrence_after_remediation'], $response['recurrence_assessed'], $response['recurrence_after_remediation_rate_percent'])],
            ]
        );

        $this->table(
            ['Behavioural Detection Integrity (proposed)', 'Score'],
            [
                ['Observability', $this->formatPercent($bdi['components']['observability'])],
                ['Recognition', $this->formatPercent($bdi['components']['recognition'])],
                ['Investigation', $this->formatPercent($bdi['components']['investigation'])],
                ['Response', $this->formatPercent($bdi['components']['response'])],
                ['Unweighted composite (only if all four components have data)', $this->formatPercent($bdi['composite_percent'])],
            ]
        );

        $this->comment($bdi['note']);
        $this->comment($report['scope']['statement']);

        return self::SUCCESS;
    }

    private function formatPercent(?float $value): string
    {
        return $value === null ? 'Unknown' : number_format($value, 1).'%';
    }

    private function formatRatio(int $numerator, int $denominator, ?float $percent): string
    {
        return $this->formatPercent($percent)." ({$numerator}/{$denominator})";
    }
}
