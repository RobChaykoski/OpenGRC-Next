<?php

namespace App\Services\Metrics\Resolvers;

use App\Enums\OutcomeMetricStatus;
use App\Services\Assets\AgentCoverageReport;
use App\Services\Metrics\MetricResult;
use App\Services\Metrics\OutcomeMetricResolver;
use Carbon\CarbonImmutable;

/**
 * How much of the known estate is actually reporting.
 *
 * The denominator is the asset register. The numerator is hosts with a fresh
 * discovery capture. A host nobody has seen is a gap, not a clean host.
 */
final class AssetCoverageResolver implements OutcomeMetricResolver
{
    public function __construct(private readonly AgentCoverageReport $coverage) {}

    public function resolve(string $key): MetricResult
    {
        $report = $this->coverage->build();
        $summary = $report['summary'];
        $sources = array_keys(array_filter($report['sources']));

        $total = (int) ($summary['assets_total'] ?? 0);
        $covered = (int) ($summary['discovery_covered'] ?? 0);
        $value = $summary['discovery_percent'] ?? null;

        $breakdown = [
            'undocumented' => (int) ($summary['undocumented'] ?? 0),
            'stale' => (int) ($summary['stale'] ?? 0),
            'critical_gaps' => (int) ($summary['critical_gaps'] ?? 0),
            'agentless' => (int) ($summary['agentless'] ?? 0),
        ];

        if ($total <= 0 || ! is_numeric($value)) {
            return new MetricResult(
                key: $key,
                value: null,
                numerator: $covered,
                denominator: $total > 0 ? $total : null,
                status: OutcomeMetricStatus::Unknown,
                sourceKeys: $sources,
                breakdown: $breakdown,
            );
        }

        return new MetricResult(
            key: $key,
            value: (float) $value,
            numerator: $covered,
            denominator: $total,
            status: OutcomeMetricStatus::Unknown,
            asOf: $this->latestActivity($report['rows']),
            sourceKeys: $sources,
            breakdown: $breakdown,
        );
    }

    /**
     * The newest capture across every source that contributes to the metric.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function latestActivity(array $rows): ?CarbonImmutable
    {
        $latest = null;

        foreach ($rows as $row) {
            foreach (['discovery', 'wazuh', 'patchmon', 'network_posture'] as $source) {
                $value = $row[$source]['collected_at'] ?? null;

                if ($value === null) {
                    continue;
                }

                $date = $value instanceof CarbonImmutable
                    ? $value
                    : CarbonImmutable::parse($value);

                if ($latest === null || $date->gt($latest)) {
                    $latest = $date;
                }
            }
        }

        return $latest;
    }
}
