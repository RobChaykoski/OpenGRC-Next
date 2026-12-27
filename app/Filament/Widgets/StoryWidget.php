<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\FrameworkMatrix;
use App\Filament\Resources\AuditResource;
use App\Filament\Resources\ControlResource;
use App\Models\Audit;
use App\Models\Control;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Gate;

/**
 * The product narrative, shown above the operational dashboard.
 *
 * The page still opens with the numbers an operator acts on; this widget
 * explains what the engine does and why the numbers belong together:
 * compliance, testing and verification. The pillar links are permission-aware
 * and disappear when the viewer cannot open the destination.
 */
class StoryWidget extends Widget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected static ?int $sort = -20;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.story-widget';

    /**
     * @return array<string, string>
     */
    public function getPillarLinks(): array
    {
        $user = auth()->user();

        if ($user === null) {
            return [];
        }

        $links = [];

        if (Gate::forUser($user)->allows('viewAny', Control::class)) {
            $links['compliance'] = ControlResource::getUrl();
        }

        if (Gate::forUser($user)->allows('viewAny', Audit::class)) {
            $links['testing'] = AuditResource::getUrl();
        }

        $links['verification'] = FrameworkMatrix::getUrl();

        return $links;
    }
}
