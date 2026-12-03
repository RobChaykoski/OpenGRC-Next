<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How reachable a dataset is, from least to most exposed.
 *
 * Unknown is a real value: an unclassified access model is not "restricted".
 */
enum DataExposure: string implements HasColor, HasLabel
{
    case ISOLATED = 'isolated';
    case RESTRICTED = 'restricted';
    case BROAD_INTERNAL = 'broad_internal';
    case EXTERNAL = 'external';
    case PUBLIC = 'public';
    case UNKNOWN = 'unknown';

    public function getLabel(): string
    {
        return match ($this) {
            self::ISOLATED => 'Isolated',
            self::RESTRICTED => 'Restricted',
            self::BROAD_INTERNAL => 'Broad internal',
            self::EXTERNAL => 'External sharing',
            self::PUBLIC => 'Public',
            self::UNKNOWN => 'Unknown',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::ISOLATED, self::RESTRICTED => 'success',
            self::BROAD_INTERNAL => 'info',
            self::EXTERNAL => 'warning',
            self::PUBLIC => 'danger',
            self::UNKNOWN => 'gray',
        };
    }

    /**
     * The 1-5 anchor used by the risk model. Null means the factor is unknown,
     * and an unknown factor must not be scored as a low one.
     */
    public function rank(): ?int
    {
        return match ($this) {
            self::ISOLATED => 1,
            self::RESTRICTED => 2,
            self::BROAD_INTERNAL => 3,
            self::EXTERNAL => 4,
            self::PUBLIC => 5,
            self::UNKNOWN => null,
        };
    }
}
