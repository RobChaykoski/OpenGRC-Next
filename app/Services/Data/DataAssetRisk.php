<?php

namespace App\Services\Data;

use App\Enums\ControlStatus;
use App\Enums\DataExposure;
use App\Models\ControlValidation;
use App\Models\DataAsset;
use Carbon\CarbonImmutable;

/**
 * A transparent, deliberately unglamorous data-risk model.
 *
 * The score is an ordinal communication aid, not a measurement. It is built
 * from five anchored factors and is only produced when every factor is known.
 * A missing count or access model is Unknown, not zero.
 */
final class DataAssetRisk
{
    /**
     * The weight of each factor in the impact half. The exposure factor is
     * applied separately so impact and reach stay distinguishable.
     */
    public const IMPACT_WEIGHTS = [
        'sensitivity' => 0.35,
        'volume' => 0.15,
        'regulatory' => 0.25,
        'business' => 0.25,
    ];

    /**
     * Impact dominates; exposure is a modifier, not a fifth equal multiplier.
     * A restricted, regulated dataset can still be high risk, and a public but
     * low-impact dataset cannot become critical on reach alone.
     */
    public const IMPACT_SHARE = 0.75;

    public const EXPOSURE_SHARE = 0.25;

    /**
     * Bands are a display rule; they do not turn the number into a measurement.
     */
    public const BANDS = [
        'low' => 40,
        'moderate' => 70,
        'elevated' => 85,
    ];

    /**
     * @return array{
     *     index: int|null,
     *     band: string,
     *     impact: float|null,
     *     exposure: int|null,
     *     factors: array<string, int|null>,
     *     missing: list<string>,
     *     controls: array{total: int, effective: int, failed: int, unknown: int, coverage: int|null, latest: CarbonImmutable|null}
     * }
     */
    public function evaluate(DataAsset $asset, bool $withControls = true): array
    {
        $factors = [
            'sensitivity' => $this->rating($asset->sensitivity),
            'volume' => $this->volumeBand($asset->record_count),
            'regulatory' => $this->regulatoryBand($asset->regulatory_regimes),
            'business' => $this->rating($asset->business_criticality),
        ];

        $exposure = $asset->exposure instanceof DataExposure
            ? $asset->exposure->rank()
            : null;

        $missing = [];

        foreach ($factors as $factor => $value) {
            if ($value === null) {
                $missing[] = match ($factor) {
                    'volume' => 'record_count',
                    'business' => 'business_criticality',
                    'regulatory' => 'regulatory_regimes',
                    default => $factor,
                };
            }
        }

        if ($exposure === null) {
            $missing[] = 'exposure';
        }

        $impact = null;
        $index = null;
        $band = 'unknown';

        if ($missing === []) {
            /** @var array{sensitivity: int, volume: int, regulatory: int, business: int} $factors */
            $impact = round(
                $factors['sensitivity'] * self::IMPACT_WEIGHTS['sensitivity']
                + $factors['volume'] * self::IMPACT_WEIGHTS['volume']
                + $factors['regulatory'] * self::IMPACT_WEIGHTS['regulatory']
                + $factors['business'] * self::IMPACT_WEIGHTS['business'],
                2,
            );

            $index = (int) round(
                self::IMPACT_SHARE * (($impact - 1) / 4 * 100)
                + self::EXPOSURE_SHARE * (($exposure - 1) / 4 * 100),
            );
            $index = max(0, min(100, $index));
            $band = $this->band($index);
        }

        return [
            'index' => $index,
            'band' => $band,
            'impact' => $impact,
            'exposure' => $exposure,
            'factors' => $factors,
            'missing' => $missing,
            'controls' => $withControls
                ? $this->controlCoverage($asset)
                : ['total' => 0, 'effective' => 0, 'failed' => 0, 'unknown' => 0, 'coverage' => null, 'latest' => null],
        ];
    }

    /**
     * Anchored volume bands. The boundaries are stated so a reader can
     * reproduce the factor; they are not a market benchmark.
     */
    public function volumeBand(?int $records): ?int
    {
        return match (true) {
            $records === null => null,
            $records < 1_000 => 1,
            $records < 10_000 => 2,
            $records < 100_000 => 3,
            $records < 1_000_000 => 4,
            default => 5,
        };
    }

    /**
     * The number of distinct regimes is a coarse proxy, deliberately. Null means
     * "not assessed"; an empty list means "none apply".
     *
     * @param  array<int, string>|null  $regimes
     */
    public function regulatoryBand(?array $regimes): ?int
    {
        if ($regimes === null) {
            return null;
        }

        return match (count(array_unique($regimes))) {
            0 => 1,
            1 => 2,
            2 => 3,
            3, 4 => 4,
            default => 5,
        };
    }

    public function band(?int $index): string
    {
        return match (true) {
            $index === null => 'unknown',
            $index <= self::BANDS['low'] => 'low',
            $index <= self::BANDS['moderate'] => 'moderate',
            $index <= self::BANDS['elevated'] => 'elevated',
            default => 'critical',
        };
    }

    /**
     * Evidence coverage over the controls linked through implementations.
     *
     * Coverage is the share of those controls whose latest validation is
     * effective. A control with no validation is Unknown. No linked controls
     * means the coverage is Unknown, not 0% and not 100%.
     *
     * @return array{total: int, effective: int, failed: int, unknown: int, coverage: int|null, latest: CarbonImmutable|null}
     */
    public function controlCoverage(DataAsset $asset): array
    {
        $controlIds = $asset->implementations()
            ->with('controls:id')
            ->get()
            ->flatMap(fn ($implementation) => $implementation->controls->pluck('id'))
            ->unique()
            ->values();

        $total = $controlIds->count();

        if ($total === 0) {
            return [
                'total' => 0,
                'effective' => 0,
                'failed' => 0,
                'unknown' => 0,
                'coverage' => null,
                'latest' => null,
            ];
        }

        $validations = ControlValidation::query()
            ->whereIn('control_id', $controlIds->all())
            ->orderByDesc('evaluated_at')
            ->orderByDesc('id')
            ->get()
            ->unique('control_id')
            ->keyBy('control_id');

        $effective = 0;
        $failed = 0;
        $unknown = 0;
        $latest = null;

        foreach ($controlIds as $controlId) {
            $validation = $validations->get($controlId);

            if ($validation === null) {
                $unknown++;

                continue;
            }

            if ($validation->evaluated_at !== null) {
                $evaluatedAt = CarbonImmutable::instance($validation->evaluated_at);

                if ($latest === null || $evaluatedAt->gt($latest)) {
                    $latest = $evaluatedAt;
                }
            }

            switch ($validation->status) {
                case ControlStatus::Effective:
                    $effective++;
                    break;
                case ControlStatus::Failed:
                    $failed++;
                    break;
                default:
                    $unknown++;
            }
        }

        return [
            'total' => $total,
            'effective' => $effective,
            'failed' => $failed,
            'unknown' => $unknown,
            'coverage' => (int) round($effective / $total * 100),
            'latest' => $latest,
        ];
    }

    private function rating(?int $value): ?int
    {
        return $value !== null && $value >= 1 && $value <= 5 ? $value : null;
    }
}
