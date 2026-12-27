<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvidenceProvenanceStatus: string implements HasColor, HasLabel
{
    case Direct = 'direct';
    case Imported = 'imported';
    case Derived = 'derived';

    public function getLabel(): string
    {
        return match ($this) {
            self::Direct => 'Direct',
            self::Imported => 'Imported',
            self::Derived => 'Derived',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Direct => 'success',
            self::Imported => 'gray',
            self::Derived => 'warning',
        };
    }
}
