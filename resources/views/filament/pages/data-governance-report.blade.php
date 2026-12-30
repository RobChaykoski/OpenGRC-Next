<x-filament-panels::page>
    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.exposure')"
            :title="__('data_governance_report.title')"
            :description="__('data_governance_report.description')"
            icon="heroicon-o-document-chart-bar"
        >
            <a href="{{ $links['sql'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('data_governance_report.actions.sql') }}
            </a>
            <a href="{{ $links['assets'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('data_governance_report.actions.assets') }}
            </a>
            <a href="{{ $links['posture'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('data_governance_report.actions.posture') }}
            </a>
        </x-grc.page-hero>

        <div class="flex flex-wrap items-center gap-3 text-xs text-gray-500 dark:text-gray-400">
            <span>{{ __('data_governance_report.generated', ['time' => $report['generated_at']->toDayDateTimeString()]) }}</span>
            <span aria-hidden="true">·</span>
            @if ($report['catalog']['last_collected'])
                <span>{{ __('data_governance_report.snapshot', ['time' => $report['catalog']['last_collected']->toDayDateTimeString()]) }}</span>
            @else
                <span>{{ __('data_governance_report.no_snapshot') }}</span>
            @endif
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-grc.stat-card
                :label="__('data_governance_report.stats.catalog_tables')"
                :value="number_format($report['catalog']['tables'])"
                :detail="__('data_governance_report.stats.catalog_tables_detail', [
                    'databases' => number_format($report['catalog']['databases']),
                    'schemas' => number_format($report['catalog']['schemas']),
                    'columns' => number_format($report['catalog']['columns']),
                ])"
                icon="heroicon-o-circle-stack"
            />
            <x-grc.stat-card
                :label="__('data_governance_report.stats.classification')"
                :value="$report['catalog']['classified_percent'] === null ? '—' : $report['catalog']['classified_percent'].'%'"
                :detail="__('data_governance_report.stats.classification_detail', [
                    'classified' => number_format($report['catalog']['classified']),
                    'total' => number_format($report['catalog']['tables']),
                    'sensitive' => number_format($report['catalog']['sensitive']),
                ])"
                :tone="($report['catalog']['classified_percent'] ?? 0) >= 90 ? 'success' : 'warning'"
                icon="heroicon-o-tag"
            />
            <x-grc.stat-card
                :label="__('data_governance_report.stats.sql_review')"
                :value="number_format($report['sql']['summary']['pending'] ?? 0)"
                :detail="__('data_governance_report.stats.sql_review_detail', [
                    'accepted' => $report['sql']['summary']['accepted'] ?? 0,
                    'stale' => $report['sql']['summary']['stale'] ?? 0,
                    'dismissed' => $report['sql']['summary']['dismissed'] ?? 0,
                ])"
                :tone="($report['sql']['summary']['pending'] ?? 0) > 0 ? 'warning' : 'success'"
                icon="heroicon-o-table-cells"
            />
            <x-grc.stat-card
                :label="__('data_governance_report.stats.data_assets')"
                :value="number_format($report['assets']['total'])"
                :detail="__('data_governance_report.stats.data_assets_detail', [
                    'catalog' => number_format($report['assets']['catalog_tables']),
                    'sql' => number_format($report['assets']['sql_databases']),
                    'manual' => number_format($report['assets']['manual']),
                    'confirmed' => number_format($report['assets']['classification_confirmed']),
                    'suggested' => number_format($report['assets']['classification_suggested']),
                ])"
                icon="heroicon-o-rectangle-stack"
            />
        </div>

        <div class="flex items-start gap-3 rounded-2xl border border-sky-200 bg-sky-50/70 p-4 text-sm text-sky-900 dark:border-sky-400/20 dark:bg-sky-400/5 dark:text-sky-200">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-sky-100 text-sky-700 dark:bg-sky-400/10 dark:text-sky-300">
                <x-filament::icon icon="heroicon-o-shield-check" class="h-4 w-4" aria-hidden="true" />
            </span>
            <div>
                <p class="font-semibold">{{ __('data_governance_report.privacy.title') }}</p>
                <p class="mt-1 leading-6">{{ __('data_governance_report.privacy.body') }}</p>
            </div>
        </div>

        <x-grc.card :title="__('data_governance_report.catalog.heading')" :description="__('data_governance_report.catalog.description')">
            @if (! $report['catalog']['configured'])
                <x-grc.empty-state icon="heroicon-o-circle-stack" :title="__('data_governance_report.catalog.heading')" :description="__('data_governance_report.catalog.not_configured')" />
            @else
                <div class="grid gap-4 lg:grid-cols-2">
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm" aria-label="{{ __('data_governance_report.catalog.heading') }}">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-3">{{ __('data_governance_report.catalog.service') }}</th>
                                    <th class="py-2 pr-3">{{ __('data_governance_report.catalog.type') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('data_governance_report.catalog.tables') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('data_governance_report.catalog.columns') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('data_governance_report.catalog.owned') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('data_governance_report.catalog.classified') }}</th>
                                    <th class="py-2">{{ __('data_governance_report.catalog.status') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($report['catalog']['services'] as $service)
                                    <tr>
                                        <td class="py-2 pr-3 font-medium text-gray-950 dark:text-white">{{ $service['name'] }}</td>
                                        <td class="py-2 pr-3 text-gray-600 dark:text-gray-300">{{ $service['type'] }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($service['tables']) }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($service['columns']) }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $service['owned_percent'] ?? '—' }}%</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $service['classified_percent'] ?? '—' }}%</td>
                                        <td class="py-2 text-gray-600 dark:text-gray-300">{{ $service['status'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <p class="text-xs text-gray-500 dark:text-gray-400 sm:col-span-2">
                            @if (($report['catalog']['test_cases'] ?? 0) > 0)
                                {{ __('data_governance_report.catalog.quality', [
                                    'tests' => number_format($report['catalog']['test_cases']),
                                    'failed' => number_format($report['catalog']['quality_failed'] ?? 0),
                                    'rate' => $report['catalog']['quality_pass_rate'] ?? '—',
                                ]) }}
                            @else
                                {{ __('data_governance_report.catalog.quality_unknown') }}
                            @endif
                        </p>
                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('data_governance_report.catalog.top_tags') }}</h3>
                            @if ($report['catalog']['top_tags'] === [])
                                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('data_governance_report.catalog.no_tags') }}</p>
                            @else
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($report['catalog']['top_tags'] as $tag => $count)
                                        <span class="rounded-lg bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-200">{{ $tag }} <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $count }}</span></span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        <div>
                            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('data_governance_report.catalog.mapped') }}</h3>
                            @if ($report['catalog']['mapped_classifications'] === [])
                                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">—</p>
                            @else
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($report['catalog']['mapped_classifications'] as $code => $count)
                                        <span class="rounded-lg bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-200">{{ $code }} <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $count }}</span></span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endif
        </x-grc.card>

        <x-grc.card :title="__('data_governance_report.sql.heading')" :description="__('data_governance_report.sql.description')">
            @if ($report['sql']['rows'] === [])
                <x-grc.empty-state icon="heroicon-o-table-cells" :title="__('data_governance_report.sql.heading')" :description="__('data_governance_report.sql.empty')" />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm" aria-label="{{ __('data_governance_report.sql.heading') }}">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-3">{{ __('data_governance_report.sql.database') }}</th>
                                <th class="py-2 pr-3">{{ __('data_governance_report.sql.service') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('data_governance_report.sql.tables') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('data_governance_report.sql.sensitive') }}</th>
                                <th class="py-2 pr-3">{{ __('data_governance_report.sql.suggestion') }}</th>
                                <th class="py-2 pr-3">{{ __('data_governance_report.sql.sensitivity') }}</th>
                                <th class="py-2 pr-3">{{ __('data_governance_report.sql.status') }}</th>
                                <th class="py-2">{{ __('data_governance_report.sql.reviewer') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($report['sql']['rows'] as $row)
                                <tr class="align-top">
                                    <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">
                                        {{ $row['database'] }}
                                        @if ($row['catalog_updated_since_review'])
                                            <p class="mt-1 text-[11px] font-normal text-amber-700 dark:text-amber-400">{{ __('data_governance_report.sql.updated_since_review') }}</p>
                                        @endif
                                    </td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $row['service'] }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($row['tables']) }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($row['sensitive']) }}</td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $row['suggestion']['classification_label'] ?? '—' }}</td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $row['suggestion']['sensitivity_label'] ?? '—' }}</td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ __('data_governance_report.sql.statuses.'.$row['status']) }}</td>
                                    <td class="py-2.5 text-gray-600 dark:text-gray-300">{{ $row['reviewed_by'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-grc.card>

        <div class="grid gap-6 xl:grid-cols-2">
            <x-grc.card :title="__('data_governance_report.assets.heading')" :description="__('data_governance_report.assets.description')">
                <dl class="grid grid-cols-2 gap-3 text-xs sm:grid-cols-3">
                    @foreach ([
                        ['label' => __('data_governance_report.assets.total'), 'value' => $report['assets']['total']],
                        ['label' => __('data_governance_report.assets.active'), 'value' => $report['assets']['active']],
                        ['label' => __('data_governance_report.assets.catalog_tables'), 'value' => $report['assets']['catalog_tables']],
                        ['label' => __('data_governance_report.assets.sql_databases'), 'value' => $report['assets']['sql_databases']],
                        ['label' => __('data_governance_report.assets.manual'), 'value' => $report['assets']['manual']],
                        ['label' => __('data_governance_report.assets.unowned'), 'value' => $report['assets']['unowned'], 'warn' => true],
                        ['label' => __('data_governance_report.assets.unclassified'), 'value' => $report['assets']['unclassified'], 'warn' => true],
                        ['label' => __('data_governance_report.assets.missing_criticality'), 'value' => $report['assets']['missing_criticality'], 'warn' => true],
                        ['label' => __('data_governance_report.assets.missing_regimes'), 'value' => $report['assets']['missing_regimes'], 'warn' => true],
                    ] as $metric)
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ $metric['label'] }}</dt>
                            <dd class="mt-1 text-lg font-semibold tabular-nums {{ ($metric['warn'] ?? false) && $metric['value'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($metric['value']) }}</dd>
                        </div>
                    @endforeach
                </dl>
                <p class="mt-3 text-[11px] text-gray-500 dark:text-gray-400">{{ __('data_governance_report.assets.applicability') }}</p>
            </x-grc.card>

            <x-grc.card :title="__('data_governance_report.trends.heading')" :description="__('data_governance_report.trends.description')">
                @if ($report['trends'] === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('data_governance_report.trends.empty') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm" aria-label="{{ __('data_governance_report.trends.heading') }}">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-3">{{ __('data_governance_report.trends.date') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('data_governance_report.trends.tables') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('data_governance_report.trends.owned') }}</th>
                                    <th class="py-2 pr-3 text-right">{{ __('data_governance_report.trends.classified') }}</th>
                                    <th class="py-2 text-right">{{ __('data_governance_report.trends.sensitive') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($report['trends'] as $point)
                                    <tr>
                                        <td class="py-2 pr-3 text-gray-600 dark:text-gray-300">{{ $point['date'] }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($point['tables']) }}</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $point['owned_percent'] ?? '—' }}%</td>
                                        <td class="py-2 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $point['classified_percent'] ?? '—' }}%</td>
                                        <td class="py-2 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($point['sensitive']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-grc.card>
        </div>
    </div>
</x-filament-panels::page>
