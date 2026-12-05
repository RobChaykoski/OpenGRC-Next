<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">
            {{ __('outcomes.title') }}
        </x-slot>

        <x-slot name="description">
            {{ __('outcomes.subtitle') }}
        </x-slot>

        @if (count($metrics) === 0)
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('outcomes.no_source') }}
            </p>
        @else
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($metrics as $key => $metric)
                    @php
                        $definition = $definitions[$key] ?? [];
                        $unit = $definition['unit'] ?? null;
                        $value = $metric->value;
                        $display = $value === null
                            ? '—'
                            : ($unit === 'percent'
                                ? rtrim(rtrim(number_format($value, 1), '0'), '.').'%'
                                : number_format($value));
                        $replacements = [
                            'covered' => $metric->numerator ?? '—',
                            'total' => $metric->denominator ?? '—',
                            'pending' => $metric->numerator ?? '—',
                            'reporting' => $metric->denominator ?? '—',
                            'percent' => $value === null
                                ? '—'
                                : rtrim(rtrim(number_format($value, 1), '0'), '.'),
                        ];
                        $actionRoute = $definition['action_route'] ?? null;
                        $actionUrl = $actionRoute !== null && \Illuminate\Support\Facades\Route::has($actionRoute)
                            ? route($actionRoute)
                            : null;
                    @endphp

                    <div class="flex flex-col rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ __('outcomes.metrics.'.$key.'.label') }}
                                </h3>
                                <p class="mt-1 text-sm leading-6 text-gray-600 dark:text-gray-300">
                                    {{ __('outcomes.metrics.'.$key.'.business', $replacements) }}
                                </p>
                            </div>

                            <x-filament::badge :color="$metric->status->getColor()">
                                {{ $metric->status->getLabel() }}
                            </x-filament::badge>
                        </div>

                        <div class="mt-4 flex items-baseline gap-2">
                            <span class="text-3xl font-semibold tabular-nums text-gray-950 dark:text-white">
                                {{ $display }}
                            </span>

                            @if ($metric->numerator !== null && $metric->denominator !== null)
                                <span class="text-sm tabular-nums text-gray-500 dark:text-gray-400">
                                    {{ $metric->numerator }} / {{ $metric->denominator }}
                                </span>
                            @endif
                        </div>

                        <div class="mt-3 flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                            @if ($metric->stale)
                                <span class="rounded-md bg-warning-50 px-2 py-1 font-medium text-warning-700 dark:bg-warning-950 dark:text-warning-300">
                                    {{ __('outcomes.stale') }}
                                </span>
                            @endif

                            @if (count($metric->sourceKeys) > 0)
                                <span>
                                    {{ __('outcomes.sources') }}:
                                    {{ collect($metric->sourceKeys)->map(fn ($source) => __('outcomes.source.'.$source))->join(', ') }}
                                </span>
                            @endif

                            @if ($metric->asOf !== null)
                                <span>
                                    {{ __('outcomes.as_of', ['time' => $metric->asOf->format('j M Y H:i')]) }}
                                </span>
                            @endif
                        </div>

                        @if ($actionUrl !== null)
                            <div class="mt-4">
                                <a
                                    href="{{ $actionUrl }}"
                                    class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400"
                                >
                                    {{ __('outcomes.metrics.'.$key.'.action') }}
                                </a>
                            </div>
                        @endif

                        <details class="mt-4 border-t border-gray-100 pt-3 text-sm text-gray-600 dark:border-gray-800 dark:text-gray-300">
                            <summary class="cursor-pointer font-medium text-gray-700 dark:text-gray-200">
                                {{ __('outcomes.technical') }}
                            </summary>

                            <p class="mt-2 leading-6">
                                {{ __('outcomes.metrics.'.$key.'.technical') }}
                            </p>

                            @if (count($metric->breakdown) > 0)
                                <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-xs">
                                    @foreach ($metric->breakdown as $label => $count)
                                        <dt class="text-gray-500 dark:text-gray-400">
                                            {{ __('outcomes.breakdown.'.$label) }}
                                        </dt>
                                        <dd class="text-right tabular-nums text-gray-700 dark:text-gray-200">
                                            {{ is_numeric($count) ? number_format((float) $count) : $count }}
                                        </dd>
                                    @endforeach
                                </dl>
                            @endif

                            @if (count($definition['frameworks'] ?? []) > 0)
                                <p class="mt-3 text-xs font-medium text-gray-500 dark:text-gray-400">
                                    {{ __('outcomes.supports') }}
                                </p>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    @foreach ($definition['frameworks'] as $framework)
                                        <span class="rounded-md bg-gray-100 px-2 py-1 text-xs text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                                            {{ $framework }}
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </details>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
