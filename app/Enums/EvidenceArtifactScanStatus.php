<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvidenceArtifactScanStatus: string implements HasColor, HasLabel
{
    case Unknown = 'unknown';
    case Clean = 'clean';
    case Suspicious = 'suspicious';
    case Malicious = 'malicious';

    public function getLabel(): string
    {
        return match ($this) {
            self::Unknown => 'Unknown',
            self::Clean => 'Clean',
            self::Suspicious => 'Suspicious',
            self::Malicious => 'Malicious',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Unknown => 'gray',
            self::Clean => 'success',
            self::Suspicious => 'warning',
            self::Malicious => 'danger',
        };
    }
}
