<x-filament-widgets::widget>
    <x-filament::section>
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold uppercase tracking-wide text-primary-600 dark:text-primary-400">
                {{ __('story.hero.eyebrow') }}
            </p>
            <h2 class="text-xl font-semibold text-gray-950 dark:text-white">
                {{ __('story.hero.title') }}
            </h2>
            <p class="max-w-4xl text-sm leading-6 text-gray-600 dark:text-gray-300">
                {{ __('story.hero.lead') }}
            </p>
        </div>

        @php($pillarLinks = $this->getPillarLinks())
        @php($pillarStats = $this->getPillarStats())

        <div class="mt-5 grid gap-4 md:grid-cols-3">
            @foreach ([
                'compliance' => 'heroicon-o-clipboard-document-check',
                'testing' => 'heroicon-o-beaker',
                'verification' => 'heroicon-o-shield-check',
            ] as $key => $icon)
                <div class="flex flex-col rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex items-center gap-3">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-primary-600 dark:bg-gray-800 dark:text-primary-400">
                            <x-filament::icon :icon="$icon" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                            {{ __('story.pillars.'.$key.'.label') }}
                        </h3>
                    </div>
                    <p class="mt-3 text-sm font-medium text-gray-800 dark:text-gray-200">
                        {{ __('story.pillars.'.$key.'.summary') }}
                    </p>
                    <p class="mt-1 text-sm leading-6 text-gray-600 dark:text-gray-300">
                        {{ __('story.pillars.'.$key.'.body') }}
                    </p>

                    @isset($pillarStats[$key])
                        <div class="mt-3 flex items-baseline gap-2">
                            <span class="text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">
                                {{ number_format($pillarStats[$key]['count']) }}
                            </span>
                            <span class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $pillarStats[$key]['label'] }}
                            </span>
                        </div>
                    @endisset

                    @isset($pillarLinks[$key])
                        <div class="mt-auto pt-4">
                            <a
                                href="{{ $pillarLinks[$key] }}"
                                class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400"
                            >
                                {{ __('story.pillars.'.$key.'.action') }} →
                            </a>
                        </div>
                    @endisset
                </div>
            @endforeach
        </div>

        @if ($this->isFirstRun())
            <div class="mt-5 rounded-xl border border-dashed border-gray-300 p-4 dark:border-gray-700">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                    {{ __('story.first_run.title') }}
                </h3>
                <p class="mt-1 text-sm leading-6 text-gray-600 dark:text-gray-300">
                    {{ __('story.first_run.body') }}
                </p>
                <ol class="mt-3 grid list-inside list-decimal gap-2 text-sm leading-6 text-gray-600 md:grid-cols-3 dark:text-gray-300">
                    <li>{{ __('story.first_run.steps.compliance') }}</li>
                    <li>{{ __('story.first_run.steps.testing') }}</li>
                    <li>{{ __('story.first_run.steps.verification') }}</li>
                </ol>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
