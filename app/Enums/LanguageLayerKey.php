<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The four audiences every user-facing object can speak to.
 *
 * Plain language is not the absence of technical or compliance language. It is
 * the first layer, with the others one click away.
 */
enum LanguageLayerKey: string implements HasLabel
{
    case Business = 'business';
    case Operational = 'operational';
    case Technical = 'technical';
    case Compliance = 'compliance';

    public function getLabel(): string
    {
        return match ($this) {
            self::Business => 'Business',
            self::Operational => 'Operational',
            self::Technical => 'Technical',
            self::Compliance => 'Compliance',
        };
    }

    /**
     * The layers a non-specialist reads by default.
     *
     * @return list<self>
     */
    public static function plainLanguage(): array
    {
        return [self::Business, self::Operational];
    }
}
