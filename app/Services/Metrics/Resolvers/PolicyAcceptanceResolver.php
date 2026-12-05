<?php

namespace App\Services\Metrics\Resolvers;

use App\Enums\OutcomeMetricStatus;
use App\Models\Policy;
use App\Models\PolicyAcknowledgement;
use App\Models\User;
use App\Services\Metrics\MetricResult;
use App\Services\Metrics\OutcomeMetricResolver;
use Carbon\CarbonImmutable;

/**
 * How much of the current policy set the current workforce has accepted.
 *
 * A stale acknowledgement is not acceptance. Only the latest acknowledgement
 * for a user and policy counts, and only when it matches the current revision.
 */
final class PolicyAcceptanceResolver implements OutcomeMetricResolver
{
    public function resolve(string $key): MetricResult
    {
        $policies = Policy::query()
            ->where(function ($query): void {
                $query->whereNull('retired_date')->orWhere('retired_date', '>=', today());
            })
            ->where(function ($query): void {
                $query->whereNull('effective_date')->orWhere('effective_date', '<=', today());
            })
            ->get();

        $users = User::query()->count();

        if ($policies->isEmpty() || $users === 0) {
            return new MetricResult(
                key: $key,
                value: null,
                numerator: null,
                denominator: null,
                status: OutcomeMetricStatus::Unknown,
                sourceKeys: ['internal'],
                breakdown: [
                    'policies' => $policies->count(),
                    'users' => $users,
                ],
            );
        }

        $revisions = $policies->mapWithKeys(
            fn (Policy $policy): array => [$policy->getKey() => $policy->currentRevision()]
        );

        $acknowledgements = PolicyAcknowledgement::query()
            ->whereIn('policy_id', $policies->pluck('id'))
            ->orderByDesc('acknowledged_at')
            ->get()
            ->unique(fn (PolicyAcknowledgement $acknowledgement): string => $acknowledgement->policy_id.'|'.$acknowledgement->user_id);

        $current = $acknowledgements->filter(
            fn (PolicyAcknowledgement $acknowledgement): bool => $acknowledgement->policy_revision === ($revisions[$acknowledgement->policy_id] ?? null)
        );

        $denominator = $policies->count() * $users;
        $numerator = $current->count();
        $value = $denominator > 0 ? round($numerator / $denominator * 100, 1) : null;
        $asOf = $acknowledgements
            ->pluck('acknowledged_at')
            ->filter()
            ->sortDesc()
            ->first();

        return new MetricResult(
            key: $key,
            value: $value,
            numerator: $numerator,
            denominator: $denominator,
            status: OutcomeMetricStatus::Unknown,
            asOf: $asOf !== null
                ? CarbonImmutable::instance($asOf)
                : CarbonImmutable::now(),
            sourceKeys: ['internal'],
            breakdown: [
                'policies' => $policies->count(),
                'users' => $users,
                'acknowledged' => $numerator,
                'outstanding' => max(0, $denominator - $numerator),
            ],
        );
    }
}
