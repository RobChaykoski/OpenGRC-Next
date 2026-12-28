<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Services\ControlPlane\EstateOverview;
use BackedEnum;
use Filament\Pages\Page;

/**
 * The estate and access control plane.
 *
 * It joins the existing CMDB, access, evidence and integration records into one
 * read-only overview. Each source remains authoritative for its own records.
 */
class Estate extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-group';

    protected static string|\UnitEnum|null $navigationGroup = 'Governance';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'estate';

    protected string $view = 'filament.pages.estate';

    public static function getNavigationLabel(): string
    {
        return __('pages.estate.title');
    }

    public function getTitle(): string
    {
        return __('pages.estate.title');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return app(EstateOverview::class)->forUser(auth()->user());
    }
}
