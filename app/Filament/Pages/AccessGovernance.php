<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use BackedEnum;
use Filament\Pages\Page;

class AccessGovernance extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-lock-closed';

    protected static string|\UnitEnum|null $navigationGroup = 'Access';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'access-governance';

    protected string $view = 'filament.pages.access-governance';

    public static function getNavigationLabel(): string
    {
        return __('access_governance.navigation.label');
    }

    public function getTitle(): string
    {
        return __('access_governance.title');
    }
}
