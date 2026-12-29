@vite('resources/js/data-map.js')
@php($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())

<x-filament-panels::page>
    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.exposure')"
            :title="__('data_map.title')"
            :description="__('data_map.intro')"
            icon="heroicon-o-share"
        >
            @can('create', \App\Models\DataAsset::class)
                <a href="{{ \App\Filament\Resources\DataAssetResource::getUrl('create') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                    {{ __('data_map.empty') }}
                </a>
            @endcan
        </x-grc.page-hero>

        @if ($assets->isNotEmpty())
            <x-grc.card>
                <form method="get" action="{{ \App\Filament\Pages\DataMap::getUrl() }}" class="grid max-w-3xl gap-4 sm:grid-cols-[14rem_1fr]">
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-950 dark:text-white" for="data-map-scope">
                            {{ __('data_map.filters.scope') }}
                        </label>
                        <select
                            id="data-map-scope"
                            name="scope"
                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-gray-900 dark:text-white"
                            x-on:change="$el.form.requestSubmit()"
                        >
                            <option value="all" @selected($filters['scope'] === 'all')>{{ __('data_map.filters.scope_all', ['count' => $filters['counts']['all']]) }}</option>
                            <option value="catalog" @selected($filters['scope'] === 'catalog')>{{ __('data_map.filters.scope_catalog', ['count' => $filters['counts']['catalog']]) }}</option>
                            <option value="sql" @selected($filters['scope'] === 'sql')>{{ __('data_map.filters.scope_sql', ['count' => $filters['counts']['sql']]) }}</option>
                            <option value="manual" @selected($filters['scope'] === 'manual')>{{ __('data_map.filters.scope_manual', ['count' => $filters['counts']['manual']]) }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-950 dark:text-white" for="data-map-asset">
                            {{ __('data_map.select') }}
                        </label>
                        <select
                            id="data-map-asset"
                            name="asset"
                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-gray-900 dark:text-white"
                            x-on:change="$el.form.requestSubmit()"
                        >
                            @foreach ($assets as $asset)
                                <option value="{{ $asset->id }}" @selected($selected?->id === $asset->id)>
                                    {{ $asset->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </form>
            </x-grc.card>
        @endif

        @if ($graph['demo'])
            <div class="rounded-lg border border-warning-200 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                <p class="font-medium">{{ __('data_map.demo.title') }}</p>
                <p class="mt-1">{{ __('data_map.demo.body') }}</p>
                @can('create', \App\Models\DataAsset::class)
                    <p class="mt-2">
                        <a class="font-medium underline" href="{{ \App\Filament\Resources\DataAssetResource::getUrl('create') }}">
                            {{ __('data_map.empty') }}
                        </a>
                    </p>
                @endcan
            </div>
        @endif

        @if ($graph['truncated'])
            <div class="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                {{ __('data_map.graph.truncated', ['limit' => \App\Services\Data\DataMapProjector::RELATION_LIMIT]) }}
            </div>
        @endif

        <x-filament::section :heading="__('data_map.graph.heading')" :description="__('data_map.graph.description')">
            <div class="grid gap-6 lg:grid-cols-[1fr_20rem]">
                <div
                    id="data-map-graph"
                    class="min-h-[32rem] w-full rounded-lg border border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-gray-950"
                    role="img"
                    aria-label="{{ __('data_map.graph.heading') }}"
                ></div>

                <aside class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                        {{ __('data_map.graph.node') }}
                    </h3>
                    <div
                        id="data-map-selection"
                        class="mt-3"
                        data-placeholder="{{ __('data_map.graph.placeholder') }}"
                    >
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ __('data_map.graph.placeholder') }}
                        </p>
                    </div>
                </aside>
            </div>

            <script type="application/json" id="data-map-labels" @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>@json($labels)</script>
            <script type="application/json" id="data-map-graph-data" @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>@json($graph)</script>
        </x-filament::section>

        <x-filament::section :heading="__('data_map.graph.table_heading')">
            <details>
                <summary class="cursor-pointer text-sm font-medium text-primary-600 dark:text-primary-400">
                    {{ __('data_map.graph.nodes') }} ({{ count($graph['nodes']) }}) ·
                    {{ __('data_map.graph.edges') }} ({{ count($graph['edges']) }})
                </summary>

                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <th class="py-2 pr-4">{{ __('data_map.graph.node') }}</th>
                                <th class="py-2 pr-4">{{ __('data_map.graph.type') }}</th>
                                <th class="py-2">{{ __('data_map.graph.risk') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($graph['nodes'] as $node)
                                <tr>
                                    <td class="py-2 pr-4 text-gray-950 dark:text-white">{{ $node['label'] }}</td>
                                    <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">
                                        {{ __('data_map.types.'.$node['type']) }}
                                    </td>
                                    <td class="py-2 text-gray-600 dark:text-gray-300">
                                        @if (isset($node['risk']))
                                            {{ $node['risk']['index'] ?? __('data_map.risk.unknown') }}
                                            · {{ __('data_map.risk.band.'.$node['risk']['band']) }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-6 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <th class="py-2 pr-4">{{ __('data_map.graph.relation') }}</th>
                                <th class="py-2 pr-4">{{ __('data_map.graph.source') }}</th>
                                <th class="py-2 pr-4">{{ __('data_map.graph.target') }}</th>
                                <th class="py-2">{{ __('data_map.graph.provenance') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($graph['edges'] as $edge)
                                <tr>
                                    <td class="py-2 pr-4 text-gray-950 dark:text-white">{{ $edge['relation'] }}</td>
                                    <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $edge['source'] }}</td>
                                    <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $edge['target'] }}</td>
                                    <td class="py-2 text-gray-600 dark:text-gray-300">{{ $edge['provenance'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </x-filament::section>

        <x-filament::section :heading="__('data_map.analytics.heading')" :description="__('data_map.analytics.description')">
            @if ($graph['demo'])
                <div class="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                    {{ __('data_map.demo.flows') }}
                </div>
            @endif

            @if ($flows['links'] !== [])
                <div id="data-map-sankey" class="mt-4 h-80 w-full"></div>
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('data_map.analytics.unknown_volume') }}
                </p>

                <script type="application/json" id="data-map-sankey-data" @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>@json($flows)</script>
            @else
                <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('data_map.analytics.no_source') }}
                </p>
            @endif

            @if ($flows['unknown'] !== [])
                <div class="mt-6 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <th class="py-2 pr-4">{{ __('data_map.graph.relation') }}</th>
                                <th class="py-2 pr-4">{{ __('data_map.graph.source') }}</th>
                                <th class="py-2">{{ __('data_map.graph.target') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($flows['unknown'] as $flow)
                                <tr>
                                    <td class="py-2 pr-4 text-gray-950 dark:text-white">{{ $flow['name'] }}</td>
                                    <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $flow['source'] }}</td>
                                    <td class="py-2 text-gray-600 dark:text-gray-300">{{ $flow['target'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('data_map.analytics.unknown_volume') }}
                    </p>
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>

@script
<script>
    (() => {
        const run = () => window.OpenGRCDataMap?.initAll()

        if (window.OpenGRCDataMap) {
            run()
        } else {
            const source = [...document.querySelectorAll('script[src]')]
                .map((script) => script.src)
                .find((src) => src.includes('data-map'))

            if (source) {
                import(source).then(run).catch(() => {})
            }
        }
    })()
</script>
@endscript
