<?php

namespace App\Services\Metrics;

use App\Enums\OutcomeMetricStatus;
use App\Models\OutcomeMetricSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Resolve, threshold, cache and snapshot the outcome metrics.
 *
 * The definition lives in config/outcome_metrics.php. The resolver measures.
 * This class applies the good/watch thresholds and the freshness rule so a
 * resolver cannot quietly disagree with the catalogue.
 */
final class OutcomeMetricProjector
{
    public function __construct(private readonly Container $container) {}

    /**
     * @return array<string, MetricResult>
     */
    public function all(bool $force = false): array
    {
        $results = [];

        foreach ($this->definitions() as $key => $definition) {
            if (($definition['enabled'] ?? false) !== true) {
                continue;
            }

            $results[$key] = $this->forKey($key, $force);
        }

        return $results;
    }

    public function forKey(string $key, bool $force = false): MetricResult
    {
        $definition = $this->definition($key);
        $cacheKey = 'outcome-metric:'.$key;
        $minutes = max(1, (int) config('outcome_metrics.refresh_minutes', 15));

        if (! $force) {
            $cached = Cache::get($cacheKey);

            if ($cached instanceof MetricResult) {
                return $cached;
            }
        }

        $resolver = $this->container->make($definition['resolver']);

        if (! $resolver instanceof OutcomeMetricResolver) {
            throw new InvalidArgumentException("Resolver for [{$key}] must implement ".OutcomeMetricResolver::class.'.');
        }

        $result = $resolver->resolve($key);
        $result = $result->withStatus(
            $this->statusFor($definition, $result),
            $this->isStale($definition, $result),
        );

        Cache::put($cacheKey, $result, now()->addMinutes($minutes));
        $this->persist($key, $definition, $result, $force);

        return $result;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        return (array) config('outcome_metrics.metrics', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(string $key): array
    {
        $metrics = (array) config('outcome_metrics.metrics', []);
        $definition = $metrics[$key] ?? null;

        if (! is_array($definition)) {
            throw new InvalidArgumentException("Unknown outcome metric [{$key}].");
        }

        return $definition;
    }

    public function latest(string $key): ?MetricResult
    {
        $snapshot = OutcomeMetricSnapshot::latestFor($key);

        return $snapshot !== null ? $this->fromSnapshot($snapshot) : null;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function statusFor(array $definition, MetricResult $result): OutcomeMetricStatus
    {
        if ($result->value === null) {
            return OutcomeMetricStatus::Unknown;
        }

        if ($result->denominator !== null && $result->denominator <= 0) {
            return OutcomeMetricStatus::Unknown;
        }

        $good = $definition['good_at'] ?? null;
        $watch = $definition['watch_at'] ?? null;

        if (! is_numeric($good) || ! is_numeric($watch)) {
            return OutcomeMetricStatus::Good;
        }

        $good = (float) $good;
        $watch = (float) $watch;
        $comparison = $definition['comparison'] ?? 'gte';

        if ($comparison === 'lte') {
            return match (true) {
                $result->value <= $good => OutcomeMetricStatus::Good,
                $result->value <= $watch => OutcomeMetricStatus::Watch,
                default => OutcomeMetricStatus::Action,
            };
        }

        return match (true) {
            $result->value >= $good => OutcomeMetricStatus::Good,
            $result->value >= $watch => OutcomeMetricStatus::Watch,
            default => OutcomeMetricStatus::Action,
        };
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function isStale(array $definition, MetricResult $result): bool
    {
        $freshness = $definition['freshness_hours'] ?? null;

        if (! is_numeric($freshness)) {
            return false;
        }

        if ($result->asOf === null) {
            return true;
        }

        return $result->asOf->lt(CarbonImmutable::now()->subHours((int) $freshness));
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function persist(string $key, array $definition, MetricResult $result, bool $force): void
    {
        $latest = OutcomeMetricSnapshot::latestFor($key);
        $minutes = max(1, (int) config('outcome_metrics.refresh_minutes', 15));

        if (! $force && $latest !== null) {
            $unchanged = $latest->status === $result->status
                && $latest->stale === $result->stale
                && $this->sameNumber($latest->value, $result->value)
                && $latest->numerator === $result->numerator
                && $latest->denominator === $result->denominator;

            if ($unchanged && $latest->computed_at->gt(now()->subMinutes($minutes))) {
                return;
            }
        }

        OutcomeMetricSnapshot::query()->create([
            'metric_key' => $key,
            'value' => $result->value,
            'numerator' => $result->numerator,
            'denominator' => $result->denominator,
            'unit' => $definition['unit'] ?? null,
            'status' => $result->status,
            'stale' => $result->stale,
            'as_of' => $result->asOf,
            'freshness_hours' => $definition['freshness_hours'] ?? null,
            'source_keys' => $result->sourceKeys,
            'evidence_record_ids' => $result->evidenceRecordIds,
            'breakdown' => $result->breakdown,
            'definition_version' => (string) ($definition['version'] ?? '1'),
            'computed_at' => now(),
        ]);
    }

    private function sameNumber(?float $left, ?float $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        return abs($left - $right) < 0.0001;
    }

    private function fromSnapshot(OutcomeMetricSnapshot $snapshot): MetricResult
    {
        return new MetricResult(
            key: $snapshot->metric_key,
            value: $snapshot->value,
            numerator: $snapshot->numerator,
            denominator: $snapshot->denominator,
            status: $snapshot->status,
            asOf: $snapshot->as_of !== null ? CarbonImmutable::instance($snapshot->as_of) : null,
            stale: $snapshot->stale,
            sourceKeys: $snapshot->source_keys ?? [],
            evidenceRecordIds: $snapshot->evidence_record_ids ?? [],
            breakdown: $snapshot->breakdown ?? [],
        );
    }
}
