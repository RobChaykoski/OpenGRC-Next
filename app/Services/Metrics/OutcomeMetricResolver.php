<?php

namespace App\Services\Metrics;

interface OutcomeMetricResolver
{
    /**
     * Measure one outcome from records OpenGRC already holds.
     *
     * A resolver must return Unknown when the source is missing, the
     * denominator is zero, or the measurement cannot be trusted. It must never
     * turn a missing source into a clean zero.
     */
    public function resolve(string $key): MetricResult;
}
