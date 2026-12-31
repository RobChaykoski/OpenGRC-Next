@if ($map)
    <div class="space-y-5">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    @if ($map['map_status'] === 'proposal')
                        <x-filament::badge color="gray">{{ __('training.badges.proposal') }}</x-filament::badge>
                    @endif

                    @if ($map['hash_verified'])
                        <x-filament::badge color="success">{{ __('training.badges.verified') }}</x-filament::badge>
                    @else
                        <x-filament::badge color="warning">{{ __('training.badges.unverified') }}</x-filament::badge>
                    @endif

                    <span class="text-xs text-gray-500 dark:text-gray-400">
                        {{ __('training.labels.source', ['source' => $map['proposed_by']]) }}
                    </span>
                </div>
                <p class="max-w-3xl text-sm leading-6 text-gray-600 dark:text-gray-300">
                    {{ __('training.help') }}
                </p>
            </div>

            <div class="text-right">
                <div class="text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">
                    {{ $map['lab_count'] }}
                </div>
                <div class="text-xs text-gray-500 dark:text-gray-400">
                    {{ __('training.labels.mapped_labs') }}
                </div>
            </div>
        </div>

        @if ($map['levels_missing'] !== [])
            <div class="rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 ring-1 ring-inset ring-warning-600/20 dark:bg-warning-500/10 dark:text-warning-300">
                {{ __('training.labels.gaps', [
                    'levels' => implode(', ', array_map(
                        fn (string $level): string => __('training.levels.'.$level),
                        $map['levels_missing'],
                    )),
                ]) }}
            </div>
        @endif

        <div class="grid gap-4 md:grid-cols-2">
            @foreach ($map['levels'] as $level => $labs)
                @if ($labs !== [])
                    <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            {{ __('training.levels.'.$level) }}
                        </h3>

                        <ul role="list" class="mt-3 space-y-4">
                            @foreach ($labs as $lab)
                                <li class="space-y-1">
                                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                                        <span class="text-sm font-semibold text-gray-950 dark:text-white">
                                            {{ $lab['title'] }}
                                        </span>
                                        <span class="text-xs text-gray-500 dark:text-gray-400">
                                            {{ $lab['track'] }}@if ($lab['minutes'])
                                                · {{ __('training.labels.minutes', ['minutes' => $lab['minutes']]) }}
                                            @endif
                                        </span>
                                    </div>
                                    <div class="font-mono text-xs text-gray-500 dark:text-gray-400">
                                        {{ $lab['slug'] }}
                                    </div>
                                    @if ($lab['url'])
                                        <a
                                            href="{{ $lab['url'] }}"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            aria-label="{{ __('training.actions.learn_aria', ['title' => $lab['title']]) }}"
                                            class="inline-flex w-fit items-center gap-1 text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400"
                                        >
                                            {{ __('training.actions.learn') }}
                                            <x-filament::icon
                                                icon="heroicon-o-arrow-top-right-on-square"
                                                class="h-4 w-4"
                                                aria-hidden="true"
                                            />
                                        </a>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endforeach
        </div>

        @if (($showEvidenceLink ?? true) && $map['evidence_url'])
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="text-gray-500 dark:text-gray-400">
                    @if ($map['collected_at'])
                        {{ __('training.labels.snapshot_date', ['date' => $map['collected_at']->format('M j, Y H:i')]) }}
                    @else
                        {{ __('training.labels.snapshot') }}
                    @endif
                </span>
                <a
                    href="{{ $map['evidence_url'] }}"
                    class="font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400"
                >
                    {{ __('training.actions.open_evidence') }} →
                </a>
            </div>
        @endif
    </div>
@endif
