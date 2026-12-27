<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvidenceSourceHealth: string implements HasColor, HasLabel
{
    case Unknown = 'unknown';
    case Healthy = 'healthy';
    case Degraded = 'degraded';
    case Unhealthy = 'unhealthy';

    public function getLabel(): string
    {
        return match ($this) {
            self::Unknown => 'Unknown',
            self::Healthy => 'Healthy',
            self::Degraded => 'Degraded',
            self::Unhealthy => 'Unhealthy',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Unknown => 'gray',
            self::Healthy => 'success',
            self::Degraded => 'warning',
            self::Unhealthy => 'danger',
        };
    }
}
