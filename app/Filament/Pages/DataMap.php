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
        $scope = (string) request()->string('scope')->toString();
        $scope = in_array($scope, ['catalog', 'sql', 'manual'], true) ? $scope : 'all';

        $base = DataAsset::query()->active();
        $counts = [
            'all' => (clone $base)->count(),
            'catalog' => (clone $base)->where('code', 'like', 'OM-%')->count(),
            'sql' => (clone $base)->where('code', 'like', 'SQL-%')->count(),
            'manual' => (clone $base)->where('code', 'not like', 'OM-%')->where('code', 'not like', 'SQL-%')->count(),
        ];

        $assets = (clone $base)
            ->when($scope === 'catalog', fn ($query) => $query->where('code', 'like', 'OM-%'))
            ->when($scope === 'sql', fn ($query) => $query->where('code', 'like', 'SQL-%'))
            ->when($scope === 'manual', fn ($query) => $query->where('code', 'not like', 'OM-%')->where('code', 'not like', 'SQL-%'))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $requested = request()->integer('asset');
        $selected = $assets->firstWhere('id', $requested) ?? $assets->first();
        $filters = [
            'scope' => $scope,
            'counts' => $counts,
        ];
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
                'filters' => $filters,
                'graph' => $graph,
                'flows' => $projector->flowsForAsset($selected),
                'labels' => $labels,
            ];
        }

        return [
            'assets' => $assets,
            'selected' => null,
            'filters' => $filters,
            'graph' => $projector->demo(),
            'flows' => $projector->demoFlows(),
            'labels' => $labels,
        ];
    }
}
