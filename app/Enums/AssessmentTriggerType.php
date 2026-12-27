<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum AssessmentTriggerType: string implements HasLabel
{
    case Manual = 'manual';
    case Scheduled = 'scheduled';
    case EventDriven = 'event_driven';

    public function getLabel(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::Scheduled => 'Scheduled',
            self::EventDriven => 'Event driven',
        };
    }
}
