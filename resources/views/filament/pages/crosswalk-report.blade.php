<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.compliance')"
            :title="__('pages.crosswalk_report.title')"
            :description="__('pages.crosswalk_report.description')"
            icon="heroicon-o-arrows-right-left"
        >
            <a href="{{ \App\Filament\Resources\ControlCrosswalkResource::getUrl('create') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('pages.crosswalk_report.create_mapping') }}
            </a>
            <a href="{{ \App\Filament\Resources\ControlCrosswalkResource::getUrl('index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                {{ __('pages.crosswalk_report.open_mappings') }}
            </a>
        </x-grc.page-hero>

        <x-grc.card>
            <div class="grid gap-4 md:grid-cols-2">
                <label class="grid gap-2 text-sm font-medium text-gray-950 dark:text-white">
                    {{ __('pages.crosswalk_report.source') }}
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="source">
                            @foreach ($standards as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>

                <label class="grid gap-2 text-sm font-medium text-gray-950 dark:text-white">
                    {{ __('pages.crosswalk_report.target') }}
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="target">
                            @foreach ($standards as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            </div>
        </x-grc.card>

        @if (! $hasPair)
            <x-grc.empty-state
                icon="heroicon-o-arrows-right-left"
                :title="__('pages.crosswalk_report.select_frameworks')"
                :description="__('pages.crosswalk_report.description')"
                :action-label="__('pages.crosswalk_report.open_mappings')"
                :action-url="\App\Filament\Resources\ControlCrosswalkResource::getUrl('index')"
            />
        @else
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <x-grc.stat-card :label="__('pages.crosswalk_report.approved_mappings')" :value="number_format($approvedCount)" :tone="$approvedCount > 0 ? 'success' : 'neutral'" />
                <x-grc.stat-card :label="__('pages.crosswalk_report.draft_mappings')" :value="number_format($draftCount)" :tone="$draftCount > 0 ? 'warning' : 'neutral'" />
                <x-grc.stat-card :label="__('pages.crosswalk_report.controls', ['code' => $sourceStandard?->code])" :value="number_format($leftTotal)" />
                <x-grc.stat-card :label="__('pages.crosswalk_report.without_mapping')" :value="number_format($leftUnmapped)" :tone="$leftUnmapped > 0 ? 'warning' : 'success'" />
                <x-grc.stat-card :label="__('pages.crosswalk_report.target_without_mapping', ['code' => $targetStandard?->code])" :value="number_format($rightUnmapped)" :tone="$rightUnmapped > 0 ? 'warning' : 'success'" />
            </div>

            <x-grc.card :title="__('pages.crosswalk_report.approved_mappings')" :description="__('pages.crosswalk_report.description')">
                @if ($rows->isEmpty())
                    <x-grc.empty-state
                        icon="heroicon-o-arrows-right-left"
                        :title="__('pages.crosswalk_report.empty_title')"
                        :description="__('pages.crosswalk_report.empty_description')"
                        :action-label="__('pages.crosswalk_report.create_mapping')"
                        :action-url="\App\Filament\Resources\ControlCrosswalkResource::getUrl('create')"
                    />
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[800px] divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
                            <thead>
                                <tr class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <th class="px-3 py-2">{{ __('pages.crosswalk_report.mapping', ['code' => $sourceStandard?->code]) }}</th>
                                    <th class="px-3 py-2">{{ __('pages.crosswalk_report.mapping', ['code' => $targetStandard?->code]) }}</th>
                                    <th class="px-3 py-2">{{ __('pages.crosswalk_report.confidence') }}</th>
                                    <th class="px-3 py-2">{{ __('pages.crosswalk_report.reviewer') }}</th>
                                    <th class="px-3 py-2">{{ __('pages.crosswalk_report.reviewed') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($rows as $row)
                                    <tr>
                                        <td class="px-3 py-3">
                                            @if ($row['left'])
                                                <a href="{{ \App\Filament\Resources\ControlResource::getUrl('view', ['record' => $row['left']]) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                                    {{ $row['left']->code }}
                                                </a>
                                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $row['left']->title }}</p>
                                            @endif
                                        </td>
                                        <td class="px-3 py-3">
                                            @if ($row['right'])
                                                <a href="{{ \App\Filament\Resources\ControlResource::getUrl('view', ['record' => $row['right']]) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                                    {{ $row['right']->code }}
                                                </a>
                                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $row['right']->title }}</p>
                                            @endif
                                        </td>
                                        <td class="px-3 py-3">{{ $row['confidence']?->getLabel() }}</td>
                                        <td class="px-3 py-3 text-gray-600 dark:text-gray-300">{{ $row['reviewer'] ?? '—' }}</td>
                                        <td class="px-3 py-3 text-gray-600 dark:text-gray-300">{{ $row['reviewed_at']?->format('M j, Y') ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-grc.card>
        @endif
    </div>
</x-filament-panels::page>
