<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DataFlowFrequency: string implements HasLabel
{
    case REAL_TIME = 'real_time';
    case HOURLY = 'hourly';
    case DAILY = 'daily';
    case WEEKLY = 'weekly';
    case MONTHLY = 'monthly';
    case AD_HOC = 'ad_hoc';

    public function getLabel(): string
    {
        return match ($this) {
            self::REAL_TIME => 'Real time',
            self::HOURLY => 'Hourly',
            self::DAILY => 'Daily',
            self::WEEKLY => 'Weekly',
            self::MONTHLY => 'Monthly',
            self::AD_HOC => 'Ad hoc',
        };
    }
}
