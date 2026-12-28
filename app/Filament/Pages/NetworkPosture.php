<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Services\Network\NetworkPostureReport;
use Filament\Pages\Page;

/**
 * Network device posture.
 *
 * Read-only. It shows the latest capture per device, the collectors that could
 * not be read, and the checks that currently fail. It does not score the estate
 * and it does not claim a device is compliant.
 */
class NetworkPosture extends Page
{
    use UsesDashboardHero;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?int $navigationSort = 40;

    protected static ?string $slug = 'network-posture';

    protected string $view = 'filament.pages.network-posture';

    /** @var array<string, mixed> */
    public array $report = [];

    public function mount(NetworkPostureReport $report): void
    {
        $this->report = $report->build();
    }

    public static function getNavigationLabel(): string
    {
        return __('network_posture.navigation');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'Exposure';
    }

    public function getTitle(): string
    {
        return __('network_posture.title');
    }

    public function canOperate(): bool
    {
        $user = auth()->user();

        return $user !== null
            && in_array($user->role(), [UserRole::Admin, UserRole::Editor], true);
    }
}
