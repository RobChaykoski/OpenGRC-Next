<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Models\DataAsset;
use App\Services\Data\DataMapProjector;
use Filament\Pages\Page;

/**
 * The exploration surface for the governance graph (ADR 0063).
 *
 * It renders a bounded ego view from the register, or a clearly labelled demo
 * estate when the register is empty. It never invents relationships.
 */
class DataMap extends Page
{
    use UsesDashboardHero;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-share';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'data-map';

    protected string $view = 'filament.pages.data-map';

    public static function getNavigationLabel(): string
    {
        return __('data_map.navigation.label');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'Exposure';
    }

    public function getTitle(): string
    {
        return __('data_map.title');
    }

    protected function getViewData(): array
    {
        $assets = DataAsset::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name']);

        $requested = request()->integer('asset');
        $selected = $assets->firstWhere('id', $requested) ?? $assets->first();
        $projector = app(DataMapProjector::class);
        $labels = [
            'types' => __('data_map.types'),
            'bands' => __('data_map.risk.band'),
            'unknown' => __('data_map.risk.unknown'),
            'risk' => __('data_map.graph.risk_label'),
            'volume' => __('data_map.analytics.volume_tooltip'),
        ];

        if ($selected instanceof DataAsset) {
            $graph = $projector->forDataAsset($selected);

            return [
                'assets' => $assets,
                'selected' => $selected,
                'graph' => $graph,
                'flows' => $projector->flowsForAsset($selected),
                'labels' => $labels,
            ];
        }

        return [
            'assets' => $assets,
            'selected' => null,
            'graph' => $projector->demo(),
            'flows' => $projector->demoFlows(),
            'labels' => $labels,
        ];
    }
}
