<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DataFlowDirection: string implements HasLabel
{
    case OUTBOUND = 'outbound';
    case INBOUND = 'inbound';
    case INTERNAL = 'internal';

    public function getLabel(): string
    {
        return match ($this) {
            self::OUTBOUND => 'Outbound',
            self::INBOUND => 'Inbound',
            self::INTERNAL => 'Internal',
        };
    }
}
