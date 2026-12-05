<?php

namespace App\Filament\Widgets;

use App\Services\Metrics\OutcomeMetricProjector;
use Filament\Widgets\Widget;

/**
 * The plain-language outcome strip.
 *
 * Each card is a projection over evidence OpenGRC already holds. The footer
 * names the source and the capture time so a reader can tell a live number from
 * an unknown one. Detailed technical and compliance information is disclosed,
 * not shown by default.
 */
class OutcomeMetricsWidget extends Widget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected static ?int $sort = -10;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.outcome-metrics';

    protected function getViewData(): array
    {
        $projector = app(OutcomeMetricProjector::class);

        return [
            'metrics' => $projector->all(),
            'definitions' => $projector->definitions(),
        ];
    }
}
