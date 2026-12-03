<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How the relationship was learned. Declared is entered by a person, observed
 * comes from a collector, inferred is derived and must be reviewed.
 */
enum DataFlowProvenance: string implements HasColor, HasLabel
{
    case DECLARED = 'declared';
    case OBSERVED = 'observed';
    case INFERRED = 'inferred';

    public function getLabel(): string
    {
        return match ($this) {
            self::DECLARED => 'Declared',
            self::OBSERVED => 'Observed',
            self::INFERRED => 'Inferred',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::DECLARED => 'info',
            self::OBSERVED => 'success',
            self::INFERRED => 'warning',
        };
    }
}
