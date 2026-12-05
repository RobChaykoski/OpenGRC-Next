<?php

namespace App\Console\Commands;

use App\Services\Metrics\MetricResult;
use App\Services\Metrics\OutcomeMetricProjector;
use Illuminate\Console\Command;

/**
 * Recompute the outcome metric projections.
 *
 * The dashboard reads the latest snapshot. This command exists so a deployment
 * can warm the snapshots after evidence collection and so an operator can see
 * what the metric layer currently believes.
 */
class RefreshOutcomeMetrics extends Command
{
    protected $signature = 'opengrc:metrics:refresh
                            {--key=* : Only refresh these metric keys}';

    protected $description = 'Recompute the outcome metric snapshots';

    public function handle(OutcomeMetricProjector $projector): int
    {
        $keys = (array) $this->option('key');
        $definitions = $projector->definitions();

        if ($keys !== []) {
            $definitions = array_intersect_key($definitions, array_flip($keys));
        }

        if ($definitions === []) {
            $this->warn('No outcome metrics matched.');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($definitions as $key => $definition) {
            $result = $projector->forKey($key, force: true);

            $rows[] = [
                $key,
                $this->formatValue($result),
                $result->status->getLabel(),
                $result->stale ? 'stale' : 'fresh',
                $result->asOf?->toIso8601String() ?? '—',
            ];
        }

        $this->table(
            ['Metric', 'Value', 'Status', 'Freshness', 'As of'],
            $rows,
        );

        return self::SUCCESS;
    }

    private function formatValue(MetricResult $result): string
    {
        if ($result->value === null) {
            return 'Unknown';
        }

        $value = rtrim(rtrim(number_format($result->value, 1), '0'), '.');

        if ($result->denominator !== null && $result->numerator !== null) {
            return $value.' ('.$result->numerator.'/'.$result->denominator.')';
        }

        return $value;
    }
}
