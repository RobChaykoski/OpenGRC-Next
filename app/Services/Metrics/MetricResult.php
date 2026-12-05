<?php

namespace App\Services\Metrics;

use App\Enums\OutcomeMetricStatus;
use Carbon\CarbonImmutable;

/**
 * One resolved outcome metric, before it is presented or persisted.
 *
 * The resolver supplies the measurement. The projector applies the configured
 * thresholds and freshness rule, so those rules live in one place.
 */
final readonly class MetricResult
{
    /**
     * @param  list<string>  $sourceKeys
     * @param  list<int>  $evidenceRecordIds
     * @param  array<string, mixed>  $breakdown
     */
    public function __construct(
        public string $key,
        public ?float $value,
        public ?int $numerator,
        public ?int $denominator,
        public OutcomeMetricStatus $status,
        public ?CarbonImmutable $asOf = null,
        public bool $stale = false,
        public array $sourceKeys = [],
        public array $evidenceRecordIds = [],
        public array $breakdown = [],
    ) {}

    public function withStatus(OutcomeMetricStatus $status, bool $stale): self
    {
        return new self(
            key: $this->key,
            value: $this->value,
            numerator: $this->numerator,
            denominator: $this->denominator,
            status: $status,
            asOf: $this->asOf,
            stale: $stale,
            sourceKeys: $this->sourceKeys,
            evidenceRecordIds: $this->evidenceRecordIds,
            breakdown: $this->breakdown,
        );
    }

    public function isUnknown(): bool
    {
        return $this->status === OutcomeMetricStatus::Unknown;
    }
}
