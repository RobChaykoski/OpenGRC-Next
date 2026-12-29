<x-filament-panels::page>
    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.exposure')"
            :title="__('dspm.title')"
            :description="__('dspm.intro.dspm_body')"
            icon="heroicon-o-chart-pie"
        />

        <div class="grid gap-4 lg:grid-cols-3">
            <x-grc.card
                :title="__('dspm.intro.dlp_title')"
                :description="__('dspm.intro.dlp_body')"
                icon="heroicon-o-shield-check"
                accent
            />
            <x-grc.card
                :title="__('dspm.intro.dspm_title')"
                :description="__('dspm.intro.dspm_body')"
                icon="heroicon-o-circle-stack"
                accent
            />
            <x-grc.card
                :title="__('dspm.intro.why_title')"
                :description="__('dspm.intro.why_body')"
                icon="heroicon-o-light-bulb"
                accent
            />
        </div>

        <div class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50/70 p-4 text-sm text-amber-900 dark:border-amber-400/20 dark:bg-amber-400/5 dark:text-amber-200">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700 dark:bg-amber-400/10 dark:text-amber-300">
                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-4 w-4" aria-hidden="true" />
            </span>
            <div>
                <p class="font-semibold">{{ __('dspm.callout.title') }}</p>
                <p class="mt-1 leading-6">{{ __('dspm.callout.body') }}</p>
            </div>
        </div>

        <x-filament::section :heading="__('dspm.host_posture.heading')" :description="__('dspm.host_posture.description')">
            @livewire(\App\Filament\Widgets\HostPostureWidget::class)
        </x-filament::section>

        <x-filament::section :heading="__('dspm.host_posture.table_heading')" :description="__('dspm.host_posture.table_description')">
            @if ($postureHosts === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('dspm.host_posture.table_empty') }}
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <th class="py-2 pr-4">{{ __('dspm.host_posture.column_asset') }}</th>
                                <th class="py-2 pr-4">{{ __('dspm.host_posture.column_inventory') }}</th>
                                <th class="py-2 pr-4">{{ __('dspm.host_posture.column_collectors') }}</th>
                                <th class="py-2 pr-4 text-right">{{ __('dspm.host_posture.column_applications') }}</th>
                                <th class="py-2 text-right">{{ __('dspm.host_posture.column_models') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($postureHosts as $host)
                                <tr class="align-top">
                                    <td class="py-3 pr-4">
                                        @if ($host['assetId'] !== null)
                                            <a
                                                class="font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400"
                                                href="{{ \App\Filament\Resources\AssetResource::getUrl('view', ['record' => $host['assetId']]) }}"
                                            >
                                                {{ $host['identifier'] }}
                                            </a>
                                        @else
                                            <span class="font-medium text-gray-950 dark:text-white">{{ $host['identifier'] }}</span>
                                        @endif
                                    </td>

                                    <td class="py-3 pr-4">
                                        @php($freshnessColor = match ($host['fresh']) {
                                            true => 'success',
                                            false => 'warning',
                                            default => 'gray',
                                        })
                                        <x-filament::badge :color="$freshnessColor">
                                            {{ match ($host['fresh']) {
                                                true => __('dspm.host_posture.current'),
                                                false => __('dspm.host_posture.stale'),
                                                default => __('dspm.host_posture.unknown'),
                                            } }}
                                        </x-filament::badge>
                                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                            @if ($host['capturedAt'] !== null)
                                                {{ $host['capturedAt']->diffForHumans() }}
                                                <span class="text-gray-400 dark:text-gray-500">·</span>
                                                {{ $host['capturedAt']->toDayDateTimeString() }}
                                            @else
                                                {{ __('dspm.host_posture.never') }}
                                            @endif
                                        </div>
                                    </td>

                                    <td class="py-3 pr-4">
                                        @if (! $host['collectorsKnown'])
                                            <x-filament::badge color="warning">{{ __('dspm.host_posture.unknown') }}</x-filament::badge>
                                        @else
                                            @php($readable = count($host['collectors']) - count($host['unreadable']))
                                            <x-filament::badge :color="$host['unreadable'] === [] ? 'success' : 'warning'">
                                                {{ __('dspm.host_posture.readable', ['readable' => $readable, 'total' => count($host['collectors'])]) }}
                                            </x-filament::badge>
                                            @if ($host['unreadable'] !== [])
                                                <div class="mt-1 flex flex-wrap gap-1">
                                                    @foreach ($host['unreadable'] as $name)
                                                        <span class="rounded bg-warning-50 px-1.5 py-0.5 text-xs text-warning-700 dark:bg-warning-500/10 dark:text-warning-300">
                                                            {{ $name }} · {{ $host['collectors'][$name]['status'] ?? __('dspm.host_posture.unknown') }}
                                                        </span>
                                                    @endforeach
                                                </div>
                                            @endif
                                        @endif
                                    </td>

                                    <td class="py-3 pr-4 text-right">
                                        @if ($host['applicationsTotal'] === null)
                                            <span class="text-gray-400 dark:text-gray-500">—</span>
                                        @else
                                            <span class="font-medium tabular-nums text-gray-950 dark:text-white">{{ $host['applicationsTotal'] }}</span>
                                            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                                {{ __('dspm.host_posture.discovered', ['count' => $host['applicationsDiscovered']]) }}
                                            </div>
                                        @endif
                                    </td>

                                    <td class="py-3 text-right">
                                        @if ($host['modelsTotal'] === null)
                                            <span class="text-gray-400 dark:text-gray-500">—</span>
                                        @else
                                            <span class="font-medium tabular-nums text-gray-950 dark:text-white">{{ $host['modelsTotal'] }}</span>
                                            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                                {{ __('dspm.host_posture.proposed', ['count' => $host['modelsProposed']]) }}
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        @livewire(\App\Filament\Widgets\DspmPostureWidget::class)

        <x-filament::section :heading="__('dspm.catalog.heading')" :description="__('dspm.catalog.description')">
            @livewire(\App\Filament\Widgets\CatalogGovernanceWidget::class)
        </x-filament::section>

        <x-filament::section :heading="__('dspm.sql.heading')" :description="__('dspm.sql.description')">
            @livewire(\App\Filament\Widgets\SqlComplianceWidget::class)
        </x-filament::section>

        <div class="grid gap-6 lg:grid-cols-2">
            @livewire(\App\Filament\Widgets\DspmCategoryChart::class)
            @livewire(\App\Filament\Widgets\DspmAgingChart::class)
        </div>

        @livewire(\App\Filament\Widgets\DspmExposedAssetsWidget::class)

        @livewire(\App\Filament\Widgets\DlpOperationsWidget::class)

        <div class="grid gap-6 lg:grid-cols-2">
            <x-filament::section :heading="__('dspm.learning.read_title')">
                <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">
                    {{ __('dspm.learning.read_body') }}
                </p>
                <ul class="mt-4 space-y-2 text-sm leading-6 text-gray-700 dark:text-gray-200">
                    @foreach (__('dspm.learning.read_items') as $item)
                        <li class="flex gap-2">
                            <span aria-hidden="true" class="mt-2 size-1.5 shrink-0 rounded-full bg-primary-500"></span>
                            <span>{{ $item }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>

            <x-filament::section :heading="__('dspm.learning.employer_title')">
                <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">
                    {{ __('dspm.learning.employer_body') }}
                </p>
                <ul class="mt-4 space-y-2 text-sm leading-6 text-gray-700 dark:text-gray-200">
                    @foreach (__('dspm.learning.employer_items') as $item)
                        <li class="flex gap-2">
                            <span aria-hidden="true" class="mt-2 size-1.5 shrink-0 rounded-full bg-primary-500"></span>
                            <span>{{ $item }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        </div>

        <x-filament::section :heading="__('dspm.next.title')">
            <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">
                {{ __('dspm.next.body') }}
            </p>
            <ul class="mt-4 grid gap-2 text-sm leading-6 text-gray-700 dark:text-gray-200 md:grid-cols-2">
                @foreach (__('dspm.next.items') as $item)
                    <li class="flex gap-2">
                        <span aria-hidden="true" class="mt-2 size-1.5 shrink-0 rounded-full bg-primary-500"></span>
                        <span>{{ $item }}</span>
                    </li>
                @endforeach
            </ul>

            <div class="mt-6 flex flex-wrap gap-x-6 gap-y-2 text-sm font-medium">
                <a class="text-primary-600 hover:text-primary-500 dark:text-primary-400" href="{{ route('filament.app.resources.discovery-findings.index') }}">
                    {{ __('dspm.links.findings') }}
                </a>
                <a class="text-primary-600 hover:text-primary-500 dark:text-primary-400" href="{{ route('filament.app.resources.discovery-scans.index') }}">
                    {{ __('dspm.links.scans') }}
                </a>
                <a class="text-primary-600 hover:text-primary-500 dark:text-primary-400" href="{{ route('filament.app.resources.assets.index') }}">
                    {{ __('dspm.links.assets') }}
                </a>
                <a class="text-primary-600 hover:text-primary-500 dark:text-primary-400" href="{{ route('filament.app.pages.assurance-matrix') }}">
                    {{ __('dspm.links.frameworks') }}
                </a>
                <a class="text-primary-600 hover:text-primary-500 dark:text-primary-400" href="{{ route('filament.admin.resources.dlp-findings.index') }}">
                    {{ __('dspm.links.dlp') }}
                </a>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
