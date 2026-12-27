<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvidenceArtifactQuarantineStatus: string implements HasColor, HasLabel
{
    case Normal = 'normal';
    case Quarantined = 'quarantined';
    case Released = 'released';

    public function getLabel(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::Quarantined => 'Quarantined',
            self::Released => 'Released',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Normal => 'success',
            self::Quarantined => 'danger',
            self::Released => 'warning',
        };
    }
}
