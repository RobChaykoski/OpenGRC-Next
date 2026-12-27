<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvidenceQualityStatus: string implements HasColor, HasLabel
{
    case Valid = 'valid';
    case Incomplete = 'incomplete';
    case Questionable = 'questionable';
    case Invalid = 'invalid';

    public function getLabel(): string
    {
        return match ($this) {
            self::Valid => 'Valid',
            self::Incomplete => 'Incomplete',
            self::Questionable => 'Questionable',
            self::Invalid => 'Invalid',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Valid => 'success',
            self::Incomplete => 'warning',
            self::Questionable => 'warning',
            self::Invalid => 'danger',
        };
    }
}
