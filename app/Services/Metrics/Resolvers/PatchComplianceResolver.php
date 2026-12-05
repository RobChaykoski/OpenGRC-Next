<?php

namespace App\Services\Metrics\Resolvers;

use App\Enums\OutcomeMetricStatus;
use App\Services\Assets\AgentCoverageReport;
use App\Services\Metrics\MetricResult;
use App\Services\Metrics\OutcomeMetricResolver;
use Carbon\CarbonImmutable;

/**
 * How many reporting systems still need security updates.
 *
 * Only hosts with a fresh PatchMon report and a numeric update count are in
 * the denominator. A host with no report is Unknown, not "patched".
 */
final class PatchComplianceResolver implements OutcomeMetricResolver
{
    public function __construct(private readonly AgentCoverageReport $coverage) {}

    public function resolve(string $key): MetricResult
    {
        $rows = $this->coverage->build()['rows'];

        $reporting = 0;
        $pending = 0;
        $criticalPending = 0;
        $securityUpdates = 0;
        $outdatedPackages = 0;
        $needsReboot = 0;
        $asOf = null;

        foreach ($rows as $row) {
            if (($row['documented'] ?? false) !== true || ($row['agentless'] ?? false) === true) {
                continue;
            }

            $patch = $row['patchmon'] ?? null;

            if (! is_array($patch) || ($patch['stale'] ?? false) === true) {
                continue;
            }

            $security = $patch['security_updates'] ?? null;

            if (! is_numeric($security)) {
                continue;
            }

            $reporting++;
            $securityUpdates += (int) $security;
            $outdatedPackages += (int) ($patch['outdated_packages'] ?? 0);

            if ((bool) ($patch['needs_reboot'] ?? false)) {
                $needsReboot++;
            }

            if ((int) $security > 0) {
                $pending++;

                if (in_array($row['priority'] ?? null, ['critical', 'high'], true)) {
                    $criticalPending++;
                }
            }

            $collected = $patch['collected_at'] ?? null;

            if ($collected !== null) {
                $date = $collected instanceof CarbonImmutable
                    ? $collected
                    : CarbonImmutable::parse($collected);

                if ($asOf === null || $date->gt($asOf)) {
                    $asOf = $date;
                }
            }
        }

        $breakdown = [
            'reporting' => $reporting,
            'security_updates' => $securityUpdates,
            'outdated_packages' => $outdatedPackages,
            'needs_reboot' => $needsReboot,
            'critical_high_pending' => $criticalPending,
        ];

        if ($reporting === 0) {
            return new MetricResult(
                key: $key,
                value: null,
                numerator: null,
                denominator: null,
                status: OutcomeMetricStatus::Unknown,
                sourceKeys: ['patchmon'],
                breakdown: $breakdown,
            );
        }

        return new MetricResult(
            key: $key,
            value: (float) $pending,
            numerator: $pending,
            denominator: $reporting,
            status: OutcomeMetricStatus::Unknown,
            asOf: $asOf,
            sourceKeys: ['patchmon'],
            breakdown: $breakdown,
        );
    }
}
