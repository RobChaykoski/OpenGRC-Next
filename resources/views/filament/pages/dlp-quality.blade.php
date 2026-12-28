<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.exposure')"
            :title="__('pages.detection_quality.title')"
            :description="__('pages.detection_quality.description', ['days' => $summary['window_days']])"
            icon="heroicon-o-adjustments-horizontal"
        >
            <a href="{{ route('filament.admin.resources.dlp-findings.index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('pages.detection_quality.open_findings') }}
            </a>
            <a href="{{ route('filament.admin.resources.dlp-policies.index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                {{ __('pages.detection_quality.open_policies') }}
            </a>
        </x-grc.page-hero>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <x-grc.stat-card :label="__('pages.detection_quality.reviewed')" :value="number_format($summary['reviewed'])" />
            <x-grc.stat-card :label="__('pages.detection_quality.false_positives')" :value="number_format($summary['false_positives'])" :tone="$summary['false_positives'] > 0 ? 'warning' : 'neutral'" />
            <x-grc.stat-card :label="__('pages.detection_quality.accepted')" :value="number_format($summary['suppressed'])" />
            <x-grc.stat-card
                :label="__('pages.detection_quality.overall_rate')"
                :value="$summary['rate'] === null ? '—' : number_format($summary['rate'], 1).'%'"
                :tone="$summary['rate'] === null ? 'neutral' : ($summary['targets_missed'] > 0 ? 'danger' : 'success')"
            />
            <x-grc.stat-card :label="__('pages.detection_quality.targets_met')" :value="$summary['targets_met'].' / '.count($summary['rows'])" :tone="$summary['targets_met'] === count($summary['rows']) ? 'success' : 'warning'" />
        </div>

        <x-grc.card :title="__('pages.detection_quality.table_heading')" :description="__('pages.detection_quality.table_description')">
            <p class="mb-3 text-sm leading-6 text-gray-600 dark:text-gray-300">
                The rate is <strong>false positives ÷ reviewed findings</strong> for the last {{ $summary['window_days'] }} days.
                Reviewed means a person recorded a disposition on the finding. A type with fewer reviewed findings than its
                minimum sample is <strong>insufficient data</strong>, not on target.
            </p>
            <p class="mb-4 max-w-4xl text-xs leading-5 text-gray-500 dark:text-gray-400">
                There is no single industry-standard false-positive percentage for DLP. Each target is a programme target
                with the requirement or benchmark recorded in the reference column. Change a target only with a reason;
                do not copy a vendor benchmark into the config silently.
            </p>

            @if ($summary['reviewed'] === 0)
                <x-grc.empty-state
                    icon="heroicon-o-adjustments-horizontal"
                    :title="__('pages.detection_quality.empty_title')"
                    :description="__('pages.detection_quality.empty_description')"
                    :action-label="__('pages.detection_quality.open_findings')"
                    :action-url="route('filament.admin.resources.dlp-findings.index')"
                />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[980px] divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
                        <thead>
                            <tr class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <th class="px-3 py-2">{{ __('pages.detection_quality.identifier_type') }}</th>
                                <th class="px-3 py-2">{{ __('pages.detection_quality.category') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('pages.detection_quality.reviewed_short') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('pages.detection_quality.false_positives') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('pages.detection_quality.accepted_short') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('pages.detection_quality.rate') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('pages.detection_quality.target') }}</th>
                                <th class="px-3 py-2">{{ __('pages.detection_quality.status') }}</th>
                                <th class="px-3 py-2">{{ __('pages.detection_quality.reference') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($summary['rows'] as $row)
                                @php
                                    [$statusLabel, $statusClass] = match ($row['status']) {
                                        'on_target' => ['On target', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200'],
                                        'above_target' => ['Above target', 'bg-rose-100 text-rose-800 dark:bg-rose-500/20 dark:text-rose-200'],
                                        default => ['Insufficient data', 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300'],
                                    };
                                @endphp
                                <tr>
                                    <td class="px-3 py-3 font-medium text-gray-950 dark:text-white">{{ $row['label'] }}</td>
                                    <td class="px-3 py-3 text-gray-600 dark:text-gray-300">{{ $row['category'] }}</td>
                                    <td class="px-3 py-3 text-right tabular-nums text-gray-600 dark:text-gray-300">
                                        {{ $row['reviewed'] }}
                                        <span class="text-xs text-gray-400">/ {{ __('pages.detection_quality.minimum', ['count' => $row['minimum_sample']]) }}</span>
                                    </td>
                                    <td class="px-3 py-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $row['false_positives'] }}</td>
                                    <td class="px-3 py-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $row['suppressed'] }}</td>
                                    <td class="px-3 py-3 text-right tabular-nums font-medium text-gray-950 dark:text-white">
                                        {{ $row['rate'] === null ? '—' : number_format($row['rate'], 1).'%' }}
                                    </td>
                                    <td class="px-3 py-3 text-right tabular-nums text-gray-600 dark:text-gray-300">
                                        {{ number_format($row['target'], 1) }}%
                                    </td>
                                    <td class="px-3 py-3">
                                        <span class="inline-flex rounded-full px-2 py-1 text-xs font-medium {{ $statusClass }}">
                                            {{ $statusLabel }}
                                        </span>
                                    </td>
                                    <td class="max-w-xs px-3 py-3 text-xs text-gray-500 dark:text-gray-400">
                                        {{ $row['reference'] }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="mt-4 text-xs leading-5 text-gray-500 dark:text-gray-400">
                    False positive: the detector should not have raised the finding. Benign / accepted is a real match
                    the programme allows, so it is not counted as a false positive. Undetermined findings are excluded
                    from the rate until someone reviews them. <strong>Accepted</strong> counts reviewed findings covered
                    by an in-force suppression; it does not change the rate.
                </p>
            @endif
        </x-grc.card>
    </div>
</x-filament-panels::page>
