<x-filament-panels::page>
    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.exposure')"
            :title="__('sql_compliance.title')"
            :description="__('sql_compliance.description')"
            icon="heroicon-o-table-cells"
        >
            <a href="{{ $links['data_assets'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('sql_compliance.links.assets') }}
            </a>
            <a href="{{ $links['data_posture'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('sql_compliance.links.posture') }}
            </a>
            <button type="button" wire:click="exportReviews" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('sql_compliance.actions.export_csv') }}
            </button>
            <a href="{{ \App\Filament\Pages\DataGovernanceReport::getUrl() }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('data_governance_report.navigation') }}
            </a>
        </x-grc.page-hero>

        <div class="flex items-start gap-3 rounded-2xl border border-sky-200 bg-sky-50/70 p-4 text-sm text-sky-900 dark:border-sky-400/20 dark:bg-sky-400/5 dark:text-sky-200">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-sky-100 text-sky-700 dark:bg-sky-400/10 dark:text-sky-300">
                <x-filament::icon icon="heroicon-o-shield-check" class="h-4 w-4" aria-hidden="true" />
            </span>
            <div>
                <p class="font-semibold">{{ __('sql_compliance.callout.title') }}</p>
                <p class="mt-1 leading-6">{{ __('sql_compliance.callout.body') }}</p>
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-grc.stat-card
                :label="__('sql_compliance.stats.databases')"
                :value="number_format($summary['databases'])"
                :detail="__('sql_compliance.stats.databases_detail', ['pending' => $summary['pending'], 'accepted' => $summary['accepted']])"
                icon="heroicon-o-circle-stack"
            />
            <x-grc.stat-card
                :label="__('sql_compliance.stats.needs_review')"
                :value="number_format($summary['pending'])"
                :detail="__('sql_compliance.stats.needs_review_detail', ['dismissed' => $summary['dismissed']])"
                :tone="$summary['pending'] > 0 ? 'warning' : 'success'"
                icon="heroicon-o-clipboard-document-check"
            />
            <x-grc.stat-card
                :label="__('sql_compliance.stats.accepted')"
                :value="number_format($summary['accepted'])"
                :detail="__('sql_compliance.stats.accepted_detail')"
                tone="success"
                icon="heroicon-o-check-badge"
            />
            <x-grc.stat-card
                :label="__('sql_compliance.stats.classification')"
                :value="$summary['classified_percent'] === null ? '—' : $summary['classified_percent'].'%'"
                :detail="$summary['tables'] > 0
                    ? __('sql_compliance.stats.classification_detail', ['classified' => number_format($summary['classified']), 'total' => number_format($summary['tables']), 'sensitive' => number_format($summary['sensitive'])])
                    : __('sql_compliance.stats.classification_unknown')"
                :tone="$summary['classified_percent'] !== null && $summary['classified_percent'] >= 90 ? 'success' : 'warning'"
                icon="heroicon-o-tag"
            />
        </div>

        <x-grc.card
            :title="__('sql_compliance.title')"
            :description="__('sql_compliance.callout.body')"
        >
            <x-slot name="actions">
                @if ($canCollect)
                    <button
                        type="button"
                        wire:click="collectCatalog"
                        class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-xs font-semibold text-gray-700 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10"
                    >
                        {{ __('sql_compliance.actions.collect_catalog') }}
                    </button>
                @elseif ($collectionBlockedReason)
                    <p class="max-w-xs text-right text-[11px] text-amber-700 dark:text-amber-400">
                        {{ __('sql_compliance.actions.collect_locked', ['reason' => $collectionBlockedReason]) }}
                    </p>
                @endif
            </x-slot>

            @if ($totalRows === 0)
                <x-grc.empty-state
                    icon="heroicon-o-table-cells"
                    :title="__('sql_compliance.empty.title')"
                    :description="__('sql_compliance.empty.description')"
                    :action-label="__('sql_compliance.links.posture')"
                    :action-url="$links['data_posture']"
                />
            @else
                <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                    <div class="flex flex-col gap-3 sm:flex-row">
                        <label class="flex flex-col gap-1 text-xs font-medium text-gray-600 dark:text-gray-300">
                            {{ __('sql_compliance.filters.search_label') }}
                            <input
                                type="search"
                                wire:model.live.debounce.300ms="search"
                                placeholder="{{ __('sql_compliance.filters.search_placeholder') }}"
                                class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 shadow-sm sm:w-72 dark:border-white/10 dark:bg-white/5 dark:text-white"
                            >
                        </label>
                        <label class="flex flex-col gap-1 text-xs font-medium text-gray-600 dark:text-gray-300">
                            {{ __('sql_compliance.filters.status_label') }}
                            <select
                                wire:model.live="statusFilter"
                                class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white"
                            >
                                <option value="all">{{ __('sql_compliance.filters.all') }}</option>
                                <option value="pending">{{ __('sql_compliance.filters.pending') }}</option>
                                <option value="accepted">{{ __('sql_compliance.filters.accepted') }}</option>
                                <option value="dismissed">{{ __('sql_compliance.filters.dismissed') }}</option>
                                <option value="stale">{{ __('sql_compliance.filters.stale') }}</option>
                            </select>
                        </label>
                    </div>
                    <div class="flex flex-col items-start gap-1 text-xs text-gray-500 dark:text-gray-400 sm:items-end">
                        <p>{{ __('sql_compliance.filters.showing', ['shown' => $filteredRows, 'total' => $totalRows]) }}</p>
                        @if ($summary['last_collected'])
                            <p>{{ __('sql_compliance.filters.last_collected', ['time' => $summary['last_collected']->diffForHumans()]) }}</p>
                        @else
                            <p>{{ __('sql_compliance.filters.never_collected') }}</p>
                        @endif
                    </div>
                </div>

                @if ($canReview)
                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            wire:click="selectAllPending"
                            class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-xs font-semibold text-gray-700 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10"
                        >
                            {{ __('sql_compliance.actions.select_all_pending') }}
                        </button>
                        <button
                            type="button"
                            wire:click="acceptSelected"
                            wire:confirm="{{ __('sql_compliance.actions.confirm_accept_selected') }}"
                            @disabled($selected === [])
                            class="inline-flex items-center gap-2 rounded-lg bg-primary-600 px-3 py-2 text-xs font-semibold text-white shadow-sm hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {{ __('sql_compliance.actions.accept_selected', ['count' => count($selected)]) }}
                        </button>
                        @if ($selected !== [])
                            <button
                                type="button"
                                wire:click="clearSelection"
                                class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-xs font-semibold text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5"
                            >
                                {{ __('sql_compliance.actions.clear_selection') }}
                            </button>
                        @endif
                    </div>
                @endif

                @if ($rows === [])
                    <p class="mt-6 rounded-xl border border-dashed border-gray-300 px-4 py-6 text-center text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
                        {{ __('sql_compliance.filters.showing', ['shown' => 0, 'total' => $totalRows]) }}
                    </p>
                @else
                    <div class="mt-5 overflow-x-auto">
                        <table class="w-full text-left text-sm" aria-label="{{ __('sql_compliance.title') }}">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    @if ($canReview)
                                        <th class="py-2 pr-3"><span class="sr-only">{{ __('sql_compliance.table.actions') }}</span></th>
                                    @endif
                                    <th class="py-2 pr-3">{{ __('sql_compliance.table.database') }}</th>
                                    <th class="py-2 pr-3">{{ __('sql_compliance.table.metadata') }}</th>
                                    <th class="py-2 pr-3">{{ __('sql_compliance.table.coverage') }}</th>
                                    <th class="py-2 pr-3">{{ __('sql_compliance.table.suggestion') }}</th>
                                    <th class="py-2 pr-3">{{ __('sql_compliance.table.review') }}</th>
                                    <th class="py-2">{{ __('sql_compliance.table.actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($rows as $row)
                                    @php($suggestion = $row['suggestion'])
                                    <tr class="align-top" wire:key="sql-database-{{ md5($row['key']) }}">
                                        @if ($canReview)
                                            <td class="py-3 pr-3">
                                                <input
                                                    type="checkbox"
                                                    value="{{ $row['key'] }}"
                                                    wire:model.live="selected"
                                                    aria-label="{{ __('sql_compliance.table.selected', ['database' => $row['database']]) }}"
                                                    class="mt-1 rounded border-gray-300 text-primary-600 shadow-sm dark:border-white/20 dark:bg-white/5"
                                                >
                                            </td>
                                        @endif

                                        <td class="py-3 pr-3">
                                            <p class="font-medium text-gray-950 dark:text-white">{{ $row['database'] }}</p>
                                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $row['service'] }}</p>
                                            @if ($row['catalog_owners'] !== [])
                                                <p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">
                                                    {{ __('sql_compliance.table.catalog_owner', ['owners' => implode(', ', $row['catalog_owners'])]) }}
                                                </p>
                                            @endif
                                            @if ($row['suggested_owner_name'])
                                                <p class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                                    {{ __('sql_compliance.table.suggested_owner', ['owner' => $row['suggested_owner_name']]) }}
                                                </p>
                                            @endif
                                            @if ($row['stale'])
                                                <x-filament::badge color="warning" class="mt-1">{{ __('sql_compliance.table.stale') }}</x-filament::badge>
                                            @endif
                                        </td>

                                        <td class="py-3 pr-3 text-xs text-gray-600 dark:text-gray-300">
                                            <p>{{ __('sql_compliance.table.metadata_detail', [
                                                'schemas' => number_format($row['schemas']),
                                                'tables' => number_format($row['tables']),
                                                'columns' => number_format($row['columns']),
                                            ]) }}</p>
                                            @if ($row['collected_at'])
                                                <p class="mt-1 text-gray-500 dark:text-gray-400">{{ $row['collected_at']->diffForHumans() }}</p>
                                            @endif
                                        </td>

                                        <td class="py-3 pr-3 text-xs text-gray-600 dark:text-gray-300">
                                            @if ($row['tables'] > 0)
                                                <p>{{ __('sql_compliance.table.owner_coverage', [
                                                    'owned' => number_format($row['owned']),
                                                    'total' => number_format($row['tables']),
                                                    'percent' => $row['owner_percent'],
                                                ]) }}</p>
                                                <p class="mt-1">{{ __('sql_compliance.table.classification_coverage', [
                                                    'classified' => number_format($row['classified']),
                                                    'total' => number_format($row['tables']),
                                                    'percent' => $row['classified_percent'],
                                                ]) }}</p>
                                            @else
                                                <p class="text-gray-500 dark:text-gray-400">{{ __('sql_compliance.table.coverage_unknown') }}</p>
                                            @endif
                                        </td>

                                        <td class="py-3 pr-3 text-xs">
                                            @if ($suggestion['classification_label'])
                                                <p class="font-medium text-gray-950 dark:text-white">{{ $suggestion['classification_label'] }}</p>
                                                @if ($suggestion['sensitivity_label'])
                                                    <p class="mt-1 text-gray-600 dark:text-gray-300">{{ __('sql_compliance.suggestion.sensitivity') }}: {{ $suggestion['sensitivity_label'] }}</p>
                                                @endif
                                                @if ($suggestion['data_type_labels'] !== [])
                                                    <p class="mt-1 text-gray-600 dark:text-gray-300">{{ __('sql_compliance.suggestion.data_types') }}: {{ implode(', ', $suggestion['data_type_labels']) }}</p>
                                                @endif
                                            @else
                                                <p class="font-medium text-amber-700 dark:text-amber-400">{{ __('sql_compliance.suggestion.not_suggested') }}</p>
                                            @endif

                                            <p class="mt-2 text-[11px] text-gray-500 dark:text-gray-400">
                                                {{ __('sql_compliance.suggestion.confidence') }}: {{ __('sql_compliance.suggestion.confidence_'.$suggestion['confidence']) }}
                                            </p>
                                            <ul class="mt-1 space-y-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                                @foreach ($suggestion['rationale'] as $reason)
                                                    <li>{{ $reason }}</li>
                                                @endforeach
                                            </ul>
                                            <p class="mt-1 text-[11px] text-gray-400 dark:text-gray-500">{{ __('sql_compliance.suggestion.regimes_note') }}</p>
                                        </td>

                                        <td class="py-3 pr-3 text-xs">
                                            <x-filament::badge :color="match ($row['status']) {
                                                'accepted' => 'success',
                                                'dismissed' => 'gray',
                                                default => 'warning',
                                            }">
                                                {{ __('sql_compliance.review.'.$row['status']) }}
                                            </x-filament::badge>
                                            @if ($row['reviewed_by'] && $row['reviewed_at'])
                                                <p class="mt-2 text-gray-500 dark:text-gray-400">
                                                    {{ __('sql_compliance.review.reviewed_by', ['reviewer' => $row['reviewed_by'], 'time' => $row['reviewed_at']->diffForHumans()]) }}
                                                </p>
                                            @endif
                                            @if ($row['catalog_updated_since_review'])
                                                <x-filament::badge color="warning" class="mt-2">{{ __('sql_compliance.review.updated_since_review') }}</x-filament::badge>
                                            @endif
                                        </td>

                                        <td class="py-3 text-xs">
                                            <div class="flex flex-col items-start gap-2">
                                                @if ($row['status'] === 'accepted' && $row['data_asset_url'])
                                                    <a href="{{ $row['data_asset_url'] }}" class="font-semibold text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                                        {{ __('sql_compliance.actions.open_asset') }}
                                                    </a>
                                                @elseif ($canReview)
                                                    <button
                                                        type="button"
                                                        wire:click="accept(@js($row['key']))"
                                                        class="rounded-lg bg-primary-600 px-2.5 py-1.5 font-semibold text-white shadow-sm hover:bg-primary-500"
                                                    >
                                                        {{ __('sql_compliance.actions.accept') }}
                                                    </button>
                                                    @if ($row['status'] === 'pending')
                                                        <button
                                                            type="button"
                                                            wire:click="dismiss(@js($row['key']))"
                                                            wire:confirm="{{ __('sql_compliance.actions.confirm_dismiss') }}"
                                                            class="rounded-lg px-2.5 py-1.5 font-semibold text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5"
                                                        >
                                                            {{ __('sql_compliance.actions.dismiss') }}
                                                        </button>
                                                    @endif
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </x-grc.card>
    </div>
</x-filament-panels::page>
