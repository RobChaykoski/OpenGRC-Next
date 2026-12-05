<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The verdict of a security outcome metric.
 *
 * Unknown is a first-class state, not a zero. A metric with no source, no
 * denominator or stale evidence must never look like a clean result.
 */
enum OutcomeMetricStatus: string implements HasColor, HasLabel
{
    case Good = 'good';
    case Watch = 'watch';
    case Action = 'action';
    case Unknown = 'unknown';

    public function getLabel(): string
    {
        return match ($this) {
            self::Good => 'Good',
            self::Watch => 'Watch',
            self::Action => 'Needs attention',
            self::Unknown => 'Unknown',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Good => 'success',
            self::Watch => 'warning',
            self::Action => 'danger',
            self::Unknown => 'gray',
        };
    }

    public function isKnown(): bool
    {
        return $this !== self::Unknown;
    }
}
