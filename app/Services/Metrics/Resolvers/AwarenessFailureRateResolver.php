<?php

namespace App\Services\Metrics\Resolvers;

use App\Enums\OutcomeMetricStatus;
use App\Models\EvidenceRecord;
use App\Services\Metrics\MetricResult;
use App\Services\Metrics\OutcomeMetricResolver;
use Carbon\CarbonImmutable;

/**
 * Weighted phishing click rate across completed Gophish campaigns.
 *
 * The connector stores one aggregate row per campaign. This resolver combines
 * those rows over a twelve-month window. A campaign without a completion date,
 * a missing `sent` count or an error is excluded; it is not counted as a zero.
 */
final class AwarenessFailureRateResolver implements OutcomeMetricResolver
{
    public function resolve(string $key): MetricResult
    {
        $cutoff = CarbonImmutable::now()->subDays(365);

        $records = EvidenceRecord::query()
            ->where('evidence_type', 'awareness-training')
            ->where('collected_at', '>=', $cutoff)
            ->orderByDesc('collected_at')
            ->get(['id', 'collected_at', 'payload']);

        $sent = 0;
        $clicked = 0;
        $submitted = 0;
        $campaigns = 0;
        $evidenceIds = [];
        $latest = null;

        foreach ($records as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];
            $stats = $payload['stats'] ?? null;
            $campaign = $payload['campaign'] ?? null;
            $period = $payload['period'] ?? null;

            if (! is_array($stats) || ! is_array($campaign) || ! is_array($period)) {
                continue;
            }

            if (in_array(strtolower((string) ($campaign['status'] ?? '')), ['error', 'cancelled'], true)) {
                continue;
            }

            $completed = $period['completedDate'] ?? null;

            // Only a completed campaign is a stable measurement. A running
            // campaign is visible in Gophish and will be counted next run.
            if (! is_string($completed) || $completed === '') {
                continue;
            }

            $campaignSent = (int) ($stats['sent'] ?? 0);

            if ($campaignSent <= 0) {
                continue;
            }

            $campaigns++;
            $sent += $campaignSent;
            $clicked += (int) ($stats['clicked'] ?? 0);
            $submitted += (int) ($stats['submittedData'] ?? 0);
            $evidenceIds[] = $record->getKey();

            $date = CarbonImmutable::parse($completed);

            if ($latest === null || $date->gt($latest)) {
                $latest = $date;
            }
        }

        $breakdown = [
            'campaigns' => $campaigns,
            'sent' => $sent,
            'clicked' => $clicked,
            'submitted' => $submitted,
        ];

        if ($sent <= 0) {
            return new MetricResult(
                key: $key,
                value: null,
                numerator: null,
                denominator: null,
                status: OutcomeMetricStatus::Unknown,
                sourceKeys: ['gophish'],
                evidenceRecordIds: $evidenceIds,
                breakdown: $breakdown,
            );
        }

        return new MetricResult(
            key: $key,
            value: round($clicked / $sent * 100, 1),
            numerator: $clicked,
            denominator: $sent,
            status: OutcomeMetricStatus::Unknown,
            asOf: $latest,
            sourceKeys: ['gophish'],
            evidenceRecordIds: $evidenceIds,
            breakdown: $breakdown,
        );
    }
}
