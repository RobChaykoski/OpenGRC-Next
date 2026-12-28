<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.risk')"
            :title="__('pages.risk_heat_map.title')"
            :description="__('pages.risk_heat_map.description')"
            icon="heroicon-o-squares-2x2"
        >
            <a href="{{ \App\Filament\Resources\RiskResource::getUrl('create') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('pages.risk_heat_map.track_risk') }}
            </a>
            <a href="{{ \App\Filament\Resources\RiskResource::getUrl('index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                {{ __('pages.risk_heat_map.open_register') }}
            </a>
        </x-grc.page-hero>

        <div class="grid gap-4 sm:grid-cols-3">
            <x-grc.stat-card
                :label="__('pages.risk_heat_map.active_risks')"
                :value="number_format($total)"
                icon="heroicon-o-fire"
                tone="accent"
            />
            <x-grc.stat-card
                :label="__('pages.risk_heat_map.above_appetite')"
                :value="number_format($aboveAppetite)"
                :detail="$thresholdLabel.' ('.$threshold.')'"
                :tone="$aboveAppetite > 0 ? 'warning' : 'success'"
                icon="heroicon-o-exclamation-triangle"
            />
            <x-grc.stat-card
                :label="__('pages.risk_heat_map.inherent_very_high')"
                :value="number_format($veryHigh)"
                :tone="$veryHigh > 0 ? 'danger' : 'success'"
                icon="heroicon-o-bolt"
            />
        </div>

        @if ($total === 0)
            <x-grc.empty-state
                icon="heroicon-o-squares-2x2"
                :title="__('pages.risk_heat_map.empty_title')"
                :description="__('pages.risk_heat_map.empty_description')"
                :action-label="__('pages.risk_heat_map.track_risk')"
                :action-url="\App\Filament\Resources\RiskResource::getUrl('create')"
            />
        @else
            <x-grc.card
                :title="__('pages.risk_heat_map.title')"
                :description="__('pages.risk_heat_map.appetite', ['label' => $thresholdLabel, 'score' => $threshold]).' '.trans_choice('pages.risk_heat_map.appetite_count', $aboveAppetite, ['count' => $aboveAppetite])"
            >
                <div class="flex flex-wrap gap-3 text-xs text-gray-600 dark:text-gray-300">
                    @foreach ([['Very low', '#bbf7d0'], ['Low', '#bfdbfe'], ['Moderate', '#fef08a'], ['High', '#fed7aa'], ['Very high', '#fecaca']] as [$legend, $color])
                        <span class="inline-flex items-center gap-2">
                            <span class="inline-block h-3 w-3 rounded-sm border border-black/10" style="background-color: {{ $color }}"></span>
                            {{ $legend }}
                        </span>
                    @endforeach
                </div>

                <div class="mt-6 grid gap-8 xl:grid-cols-2">
                    @foreach (['inherent' => $inherent, 'residual' => $residual] as $prefix => $matrix)
                        <div>
                            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                                {{ __('pages.risk_heat_map.'.$prefix) }}
                            </h3>

                            <table class="mt-3 w-full table-fixed border-collapse text-center text-sm">
                                <thead>
                                    <tr>
                                        <th class="w-24 border border-gray-200 px-2 py-2 text-left text-xs font-medium text-gray-500 dark:border-white/10 dark:text-gray-400">
                                            {{ __('pages.risk_heat_map.likelihood_impact') }}
                                        </th>
                                        @foreach ([1, 2, 3, 4, 5] as $impact)
                                            <th class="border border-gray-200 px-2 py-2 text-xs font-medium text-gray-500 dark:border-white/10 dark:text-gray-400">
                                                {{ $impact }}
                                            </th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($levels as $likelihood)
                                        <tr>
                                            <th class="border border-gray-200 px-2 py-2 text-left text-xs font-medium text-gray-500 dark:border-white/10 dark:text-gray-400">
                                                {{ $likelihood }}
                                            </th>

                                            @foreach ([1, 2, 3, 4, 5] as $impact)
                                                @php
                                                    $score = $likelihood * $impact;
                                                    $count = $matrix[$likelihood.'-'.$impact] ?? 0;
                                                    $url = \App\Filament\Resources\RiskResource::getUrl('index').'?'.http_build_query([
                                                        'tableFilters' => [
                                                            $prefix.'_likelihood' => ['value' => (string) $likelihood],
                                                            $prefix.'_impact' => ['value' => (string) $impact],
                                                            'is_active' => ['value' => '1'],
                                                        ],
                                                    ]);
                                                @endphp

                                                <td class="border border-gray-200 p-0 align-middle dark:border-white/10" style="background-color: {{ $colors[$score] }}; color: #111827; @if ($score >= $threshold) box-shadow: inset 0 0 0 2px #111827; @endif">
                                                    @if ($count > 0)
                                                        <a
                                                            href="{{ $url }}"
                                                            title="{{ \App\Enums\RiskLevel::fromScore($score)->getLabel() }} ({{ $score }}): {{ $count }} risk{{ $count === 1 ? '' : 's' }}"
                                                            class="block px-2 py-3 font-semibold underline"
                                                        >
                                                            {{ $count }}
                                                        </a>
                                                    @else
                                                        <span class="block px-2 py-3 text-gray-500">—</span>
                                                    @endif
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endforeach
                </div>

                <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('pages.risk_heat_map.rows_columns_help') }}
                </p>
            </x-grc.card>
        @endif
    </div>
</x-filament-panels::page>
