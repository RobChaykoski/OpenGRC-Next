<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.compliance')"
            :title="__('assurance.page.title')"
            :description="__('assurance.framework.help')"
            icon="heroicon-o-table-cells"
        />

        <x-grc.card>
            <div class="max-w-xl">
                <label for="framework" class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">
                    {{ __('assurance.framework.label') }}
                </label>

                <x-filament::input.wrapper>
                    <x-filament::input.select id="framework" wire:model.live="framework">
                        @forelse ($frameworks as $code => $name)
                            <option value="{{ $code }}" @selected($framework === $code)>{{ $name }}</option>
                        @empty
                            <option value="">{{ __('assurance.framework.none') }}</option>
                        @endforelse
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        </x-grc.card>

        @php($score = $this->score())
        @php($trend = $this->trend())

        @if ($score)
            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('assurance.score.heading') }}</h2>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-6">
                <x-grc.stat-card
                    :label="__('assurance.score.total')"
                    :value="$score['score'].'/100'"
                    :detail="__('assurance.score.counts', ['reviewed' => $score['counts']['reviewed'], 'outcomes' => $score['outcomes']])"
                    :tone="($score['counts']['failing'] ?? 0) > 0 ? 'danger' : ($score['score'] >= 80 ? 'success' : ($score['score'] >= 60 ? 'warning' : 'danger'))"
                    icon="heroicon-o-shield-check"
                />

                @foreach (['reviewed', 'evidence', 'quality', 'automation', 'monitoring'] as $componentKey)
                    <x-grc.stat-card
                        :label="__('assurance.score.components.'.$componentKey)"
                        :value="$score['components'][$componentKey]['value'].'%'"
                        :detail="__('assurance.score.weight', ['weight' => $score['components'][$componentKey]['weight']])"
                    />
                @endforeach
            </div>

            @if (($score['counts']['failing'] ?? 0) > 0)
                <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-800 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-200">
                    {{ __('assurance.score.failing', ['count' => $score['counts']['failing']]) }}
                </div>
            @endif

            <p class="text-xs leading-5 text-gray-500 dark:text-gray-400">
                {{ __('assurance.score.help') }}
                @if ($trend)
                    {{ __('assurance.score.trend', ['change' => ($trend['change'] >= 0 ? '+' : '').$trend['change'], 'days' => $trend['days']]) }}
                @else
                    {{ __('assurance.score.no_trend') }}
                @endif
            </p>
        @else
            <x-grc.empty-state
                icon="heroicon-o-table-cells"
                :title="__('assurance.empty.heading')"
                :description="__('assurance.empty.description')"
            />
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
