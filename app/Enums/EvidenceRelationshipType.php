<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvidenceRelationshipType: string implements HasColor, HasLabel
{
    case ObservedOn = 'observed_on';
    case Supports = 'supports';
    case Contradicts = 'contradicts';
    case DerivedFrom = 'derived_from';
    case Corroborates = 'corroborates';
    case RelatedTo = 'related_to';
    case Supersedes = 'supersedes';

    public function getLabel(): string
    {
        return match ($this) {
            self::ObservedOn => 'Observed on',
            self::Supports => 'Supports',
            self::Contradicts => 'Contradicts',
            self::DerivedFrom => 'Derived from',
            self::Corroborates => 'Corroborates',
            self::RelatedTo => 'Related to',
            self::Supersedes => 'Supersedes',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::ObservedOn => 'info',
            self::Supports => 'success',
            self::Contradicts => 'danger',
            self::DerivedFrom => 'gray',
            self::Corroborates => 'success',
            self::RelatedTo => 'gray',
            self::Supersedes => 'warning',
        };
    }
}
