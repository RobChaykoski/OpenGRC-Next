<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DataFlowMethod: string implements HasLabel
{
    case API = 'api';
    case EXPORT = 'export';
    case SYNC = 'sync';
    case BACKUP = 'backup';
    case MANUAL = 'manual';
    case OTHER = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::API => 'API',
            self::EXPORT => 'Export',
            self::SYNC => 'Sync',
            self::BACKUP => 'Backup',
            self::MANUAL => 'Manual',
            self::OTHER => 'Other',
        };
    }
}
