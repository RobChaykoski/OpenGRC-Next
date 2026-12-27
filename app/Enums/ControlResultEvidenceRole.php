<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ControlResultEvidenceRole: string implements HasColor, HasLabel
{
    case Supports = 'supports';
    case Contradicts = 'contradicts';
    case Context = 'context';
    case Excluded = 'excluded';

    public function getLabel(): string
    {
        return match ($this) {
            self::Supports => 'Supports',
            self::Contradicts => 'Contradicts',
            self::Context => 'Context',
            self::Excluded => 'Excluded',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Supports => 'success',
            self::Contradicts => 'danger',
            self::Context => 'gray',
            self::Excluded => 'warning',
        };
    }
}
