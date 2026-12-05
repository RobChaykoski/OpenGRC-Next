<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How honestly a practice maps to a framework control.
 *
 * "Related" is not "full". The distinction stops a crosswalk from implying
 * coverage it cannot prove.
 */
enum PracticeMappingType: string implements HasColor, HasLabel
{
    case Full = 'full';
    case Partial = 'partial';
    case Related = 'related';
    case Gap = 'gap';

    public function getLabel(): string
    {
        return match ($this) {
            self::Full => 'Full',
            self::Partial => 'Partial',
            self::Related => 'Related',
            self::Gap => 'Gap',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Full => 'success',
            self::Partial => 'warning',
            self::Related => 'info',
            self::Gap => 'danger',
        };
    }
}
