<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvidenceIntegrityStatus: string implements HasColor, HasLabel
{
    case Verified = 'verified';
    case Unverified = 'unverified';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Verified => 'Verified',
            self::Unverified => 'Unverified',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Verified => 'success',
            self::Unverified => 'gray',
            self::Failed => 'danger',
        };
    }
}
