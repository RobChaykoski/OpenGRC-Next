<?php

namespace App\Filament\Pages\Concerns;

use Illuminate\Contracts\Support\Htmlable;

/**
 * Custom pages render their own dashboard-style hero instead of Filament's
 * default page heading, so the page reads like the command center.
 */
trait UsesDashboardHero
{
    public function getHeading(): string|Htmlable|null
    {
        return null;
    }
}
