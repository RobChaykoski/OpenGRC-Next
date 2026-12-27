<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ControlResultFreshness: string implements HasColor, HasLabel
{
    case Fresh = 'fresh';
    case Stale = 'stale';
    case Unknown = 'unknown';

    public function getLabel(): string
    {
        return match ($this) {
            self::Fresh => 'Fresh',
            self::Stale => 'Stale',
            self::Unknown => 'Unknown',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Fresh => 'success',
            self::Stale => 'warning',
            self::Unknown => 'gray',
        };
    }
}
