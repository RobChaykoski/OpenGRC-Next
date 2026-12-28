<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Services\ControlPlane\ApiConversationOverview;
use BackedEnum;
use Filament\Pages\Page;

/**
 * Metadata-only API conversation monitor for app-to-app connectivity.
 */
class ApiConversations extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static string|\UnitEnum|null $navigationGroup = 'Governance';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'api-conversations';

    protected string $view = 'filament.pages.api-conversations';

    public static function getNavigationLabel(): string
    {
        return __('pages.api_conversations.title');
    }

    public function getTitle(): string
    {
        return __('pages.api_conversations.title');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $direction = request()->query('direction');
        $target = request()->query('target');

        return [
            'overview' => app(ApiConversationOverview::class)->overview(
                is_string($direction) ? $direction : null,
                is_string($target) ? $target : null,
            ),
            'estate_url' => Estate::getUrl(),
        ];
    }
}
