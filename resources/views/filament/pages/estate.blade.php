<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.governance')"
            :title="__('pages.estate.title')"
            :description="__('pages.estate.description')"
            icon="heroicon-o-rectangle-group"
        >
            @if ($links['assets'])
                <a href="{{ $links['assets'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                    {{ __('pages.estate.assets') }}
                </a>
            @endif
            @if ($links['coverage'])
                <a href="{{ $links['coverage'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                    {{ __('pages.estate.gaps_review') }}
                </a>
            @endif
            <a href="{{ $links['access'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('access_governance.navigation.label') }}
            </a>
            @if ($links['api_conversations'])
                <a href="{{ $links['api_conversations'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                    {{ __('pages.api_conversations.title') }}
                </a>
            @endif
        </x-grc.page-hero>

        @php
            $pullSources = collect($evidence_sources)->where('push', false);
            $pushSources = collect($evidence_sources)->where('push', true);
            $enabledSources = $pullSources->where('enabled', true)->count();
            $unhealthySources = $pullSources->where('enabled', true)->whereNotIn('health', ['Healthy'])->count();
            $receivingPush = $pushSources->where('records', '>', 0)->count();
        @endphp

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @if ($assets)
                <a href="{{ $links['assets'] ?? '#' }}" class="block">
                    <x-grc.stat-card
                        :label="__('pages.estate.assets')"
                        :value="number_format($assets['total'])"
                        :detail="__('pages.estate.assets_detail', ['active' => $assets['active'], 'owned' => $assets['percent'] ?? 0])"
                        :tone="($assets['percent'] ?? 0) === 100.0 ? 'success' : 'warning'"
                        icon="heroicon-o-cube"
                    />
                </a>
            @endif

            @if ($applications)
                <a href="{{ $links['applications'] ?? '#' }}" class="block">
                    <x-grc.stat-card
                        :label="__('pages.estate.applications')"
                        :value="number_format($applications['total'])"
                        :detail="__('pages.estate.applications_detail', ['discovered' => $applications['discovered'], 'approved' => $applications['approved']])"
                        icon="heroicon-o-squares-plus"
                    />
                </a>
            @endif

            @if ($data_assets)
                <a href="{{ $links['data_assets'] ?? '#' }}" class="block">
                    <x-grc.stat-card
                        :label="__('pages.estate.data_assets')"
                        :value="number_format($data_assets['total'])"
                        :detail="__('pages.estate.data_assets_detail', ['active' => $data_assets['active'], 'classified' => $data_assets['classified']])"
                        icon="heroicon-o-circle-stack"
                    />
                </a>
            @endif

            @if ($identities)
                <a href="{{ $links['identities'] ?? '#' }}" class="block">
                    <x-grc.stat-card
                        :label="__('pages.estate.identities')"
                        :value="number_format($identities['total'])"
                        :detail="__('pages.estate.identities_detail', ['with_reference' => $identities['with_reference'], 'due' => $identities['rotation_due']])"
                        :tone="$identities['rotation_due'] > 0 ? 'danger' : 'neutral'"
                        icon="heroicon-o-key"
                    />
                </a>
            @endif

            <a href="{{ $links['evidence_sources'] ?? $links['coverage'] ?? '#' }}" class="block">
                <x-grc.stat-card
                    :label="__('pages.estate.sources')"
                    :value="number_format(count($evidence_sources))"
                    :detail="__('pages.estate.sources_detail', ['enabled' => $enabledSources, 'push' => $pushSources->count(), 'receiving' => $receivingPush, 'unhealthy' => $unhealthySources])"
                    :tone="$unhealthySources > 0 ? 'warning' : 'success'"
                    icon="heroicon-o-signal"
                />
            </a>

            @if ($open_findings !== null)
                <x-grc.stat-card
                    :label="__('pages.estate.findings')"
                    :value="number_format($open_findings)"
                    :detail="__('pages.estate.findings_detail')"
                    :tone="$open_findings > 0 ? 'warning' : 'success'"
                    icon="heroicon-o-exclamation-triangle"
                />
            @endif
        </div>

        <section aria-labelledby="estate-platforms-heading">
            <div class="mb-3">
                <h2 id="estate-platforms-heading" class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('pages.estate.platforms_heading') }}</h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('pages.estate.platforms_description') }}</p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($platforms as $platform)
                    <x-grc.card :title="$platform['label']" :description="$platform['role']" :href="$platform['url']" :link-label="__('pages.estate.open_link')">
                        <div class="flex items-start justify-between gap-3">
                            <x-filament::badge :color="$platform['tone'] === 'neutral' ? 'gray' : $platform['tone']">
                                {{ $platform['status'] }}
                            </x-filament::badge>
                        </div>
                        <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $platform['detail'] }}</p>
                    </x-grc.card>
                @endforeach
            </div>
        </section>

        <div class="grid gap-6 xl:grid-cols-2">
            <x-grc.card
                :title="__('pages.estate.coverage')"
                :description="__('pages.estate.coverage_description')"
                :href="$links['coverage']"
                :link-label="__('pages.estate.gaps_review')"
            >
                @if ($coverage === null)
                    <x-grc.empty-state
                        icon="heroicon-o-cube"
                        :title="__('pages.estate.coverage')"
                        :description="__('pages.estate.gaps_empty')"
                    />
                @else
                    @php($summary = $coverage['summary'])

                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        {{ __('pages.estate.coverage_documented', ['documented' => $summary['documented'] ?? 0, 'total' => $summary['assets_total'] ?? 0]) }}
                    </p>

                    <dl class="mt-4 grid grid-cols-2 gap-3 text-xs">
                        @foreach ([
                            ['label' => __('pages.estate.coverage_wazuh'), 'value' => $summary['wazuh_percent'] ?? null],
                            ['label' => __('pages.estate.coverage_patchmon'), 'value' => $summary['patchmon_percent'] ?? null],
                            ['label' => __('pages.estate.coverage_network'), 'value' => $summary['network_posture_percent'] ?? null],
                            ['label' => __('pages.estate.coverage_discovery'), 'value' => $summary['discovery_percent'] ?? null],
                        ] as $bar)
                            <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                                <dt class="flex items-center justify-between gap-2 text-gray-600 dark:text-gray-300">
                                    <span>{{ $bar['label'] }}</span>
                                    <span class="font-semibold tabular-nums text-gray-950 dark:text-white">
                                        {{ $bar['value'] === null ? '—' : $bar['value'].'%' }}
                                    </span>
                                </dt>
                                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                                    <div class="h-full rounded-full bg-grcblue-500" style="width: {{ max(0, min(100, (float) ($bar['value'] ?? 0))) }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </dl>

                    <div class="mt-4 grid grid-cols-2 gap-3 text-xs">
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <p class="text-gray-500 dark:text-gray-400">{{ __('pages.estate.coverage_unowned') }}</p>
                            <p class="mt-1 text-lg font-semibold tabular-nums {{ ($summary['unowned'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">
                                {{ number_format($summary['unowned'] ?? 0) }}
                            </p>
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <p class="text-gray-500 dark:text-gray-400">{{ __('pages.estate.coverage_critical') }}</p>
                            <p class="mt-1 text-lg font-semibold tabular-nums {{ ($summary['critical_gaps'] ?? 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-950 dark:text-white' }}">
                                {{ number_format($summary['critical_gaps'] ?? 0) }}
                            </p>
                        </div>
                    </div>

                    <h3 class="mt-5 text-sm font-semibold text-gray-950 dark:text-white">{{ __('pages.estate.gaps_heading') }}</h3>

                    @if ($coverage['gaps'] === [])
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('pages.estate.gaps_empty') }}</p>
                    @else
                        <div class="mt-3 overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="py-2 pr-3">{{ __('pages.estate.gaps_asset') }}</th>
                                        <th class="py-2 pr-3">{{ __('pages.estate.gaps_priority') }}</th>
                                        <th class="py-2 pr-3">{{ __('pages.estate.gaps_gaps') }}</th>
                                        <th class="py-2"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                    @foreach ($coverage['gaps'] as $gap)
                                        <tr>
                                            <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $gap['asset_name'] }}</td>
                                            <td class="py-2.5 pr-3">
                                                <x-filament::badge :color="match ($gap['priority']) { 'critical' => 'danger', 'high' => 'warning', 'medium' => 'info', default => 'gray' }">
                                                    {{ __('coverage.priority.'.$gap['priority']) }}
                                                </x-filament::badge>
                                            </td>
                                            <td class="py-2.5 pr-3">
                                                <div class="flex flex-wrap gap-1">
                                                    @foreach (array_slice($gap['gaps'], 0, 3) as $item)
                                                        <span class="rounded-md bg-gray-100 px-1.5 py-0.5 text-xs text-gray-700 dark:bg-white/10 dark:text-gray-300">{{ __('coverage.gaps.'.$item) }}</span>
                                                    @endforeach
                                                </div>
                                            </td>
                                            <td class="py-2.5 text-right">
                                                @if ($gap['asset_id'])
                                                    <a href="{{ \App\Filament\Resources\AssetResource::getUrl('view', ['record' => $gap['asset_id']]) }}" class="text-xs font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                                        {{ __('pages.estate.gaps_open') }}
                                                    </a>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endif
            </x-grc.card>

            <x-grc.card
                :title="__('pages.estate.catalog')"
                :description="__('pages.estate.catalog_description')"
                :href="$links['data_posture']"
                :link-label="__('pages.estate.open_link')"
            >
                @if (! ($catalog['configured'] ?? false))
                    <x-grc.empty-state
                        icon="heroicon-o-circle-stack"
                        :title="__('pages.estate.catalog')"
                        :description="__('pages.estate.catalog_not_connected')"
                        :action-label="__('pages.estate.gaps_review')"
                        :action-url="$links['data_posture']"
                    />
                @else
                    <dl class="grid grid-cols-2 gap-3 text-sm">
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ __('pages.estate.catalog_services') }}</dt>
                            <dd class="mt-1 text-xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($catalog['services']) }}</dd>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('pages.estate.catalog_inventory_tree', ['databases' => number_format($catalog['databases'] ?? 0), 'schemas' => number_format($catalog['schemas'] ?? 0)]) }}</p>
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ __('pages.estate.catalog_tables') }}</dt>
                            <dd class="mt-1 text-xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($catalog['tables']) }}</dd>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('pages.estate.catalog_columns_count', ['columns' => number_format($catalog['columns'] ?? 0)]) }}</p>
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ __('pages.estate.catalog_owned') }}</dt>
                            <dd class="mt-1 text-xl font-semibold tabular-nums {{ ($catalog['owner_percent'] ?? 0) >= 90 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}">
                                {{ $catalog['owner_percent'] === null ? '—' : $catalog['owner_percent'].'%' }}
                            </dd>
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ __('pages.estate.catalog_classified') }}</dt>
                            <dd class="mt-1 text-xl font-semibold tabular-nums {{ ($catalog['classified_percent'] ?? 0) >= 90 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}">
                                {{ $catalog['classified_percent'] === null ? '—' : $catalog['classified_percent'].'%' }}
                            </dd>
                        </div>
                    </dl>

                    @if ($catalog['last_collected'])
                        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('pages.estate.catalog_last_collected', ['time' => $catalog['last_collected']->diffForHumans()]) }}
                        </p>
                    @endif

                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-3">{{ __('pages.estate.catalog_table_service') }}</th>
                                    <th class="py-2 pr-3">{{ __('pages.estate.catalog_table_type') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('pages.estate.catalog_table_tables') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('pages.estate.catalog_table_owned') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('pages.estate.catalog_table_classified') }}</th>
                                    <th class="py-2">{{ __('pages.estate.catalog_table_status') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($catalog['rows'] as $row)
                                    <tr>
                                        <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</td>
                                        <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $row['type'] }}</td>
                                        <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($row['tables']) }}</td>
                                        <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $row['owner_percent'] === null ? '—' : $row['owner_percent'].'%' }}</td>
                                        <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $row['classified_percent'] === null ? '—' : $row['classified_percent'].'%' }}</td>
                                        <td class="py-2.5">
                                            <x-filament::badge :color="$row['status_color']">{{ $row['status'] }}</x-filament::badge>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-grc.card>
        </div>

        <x-grc.card
            :title="__('pages.estate.sources_heading')"
            :description="__('pages.estate.sources_description')"
            :href="$links['evidence_sources']"
            :link-label="$links['evidence_sources'] ? __('pages.estate.sources_manage') : null"
        >
            @if ($evidence_sources === [])
                <x-grc.empty-state
                    icon="heroicon-o-signal"
                    :title="__('pages.estate.sources_empty')"
                />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-3">{{ __('pages.estate.sources_name') }}</th>
                                <th class="py-2 pr-3">{{ __('pages.estate.sources_type') }}</th>
                                <th class="py-2 pr-3">{{ __('pages.estate.sources_health') }}</th>
                                <th class="py-2">{{ __('pages.estate.sources_last_success') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($evidence_sources as $source)
                                <tr>
                                    <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">
                                        {{ $source['name'] }}
                                        @if ($source['push'])
                                            <span class="ml-1 rounded-md bg-gray-100 px-1.5 py-0.5 text-[11px] font-normal text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ __('pages.estate.sources_push_badge') }}</span>
                                        @elseif (! $source['enabled'])
                                            <span class="ml-1 text-xs font-normal text-gray-500 dark:text-gray-400">({{ __('pages.estate.platform_status.disabled') }})</span>
                                        @endif
                                        @if ($source['records'] > 0)
                                            <span class="ml-1 block text-[11px] font-normal text-gray-400">{{ __('pages.estate.sources_records', ['count' => number_format($source['records'])]) }}</span>
                                        @endif
                                    </td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $source['type'] }}</td>
                                    <td class="py-2.5 pr-3">
                                        <x-filament::badge :color="$source['health_color']">{{ $source['health'] }}</x-filament::badge>
                                    </td>
                                    <td class="py-2.5 text-gray-500 dark:text-gray-400">
                                        {{ $source['last_success']?->diffForHumans() ?? __('pages.estate.sources_never') }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-grc.card>
    </div>
</x-filament-panels::page>
