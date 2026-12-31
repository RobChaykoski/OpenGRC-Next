<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        {{-- Hero --}}
        <section class="relative overflow-hidden rounded-3xl bg-slate-900 px-6 py-8 text-white shadow-xl ring-1 ring-white/10 sm:px-8 lg:px-10">
            <div aria-hidden="true" class="pointer-events-none absolute -right-24 -top-24 h-72 w-72 rounded-full bg-primary-500/20 blur-3xl"></div>
            <div aria-hidden="true" class="pointer-events-none absolute -bottom-32 left-1/3 h-72 w-72 rounded-full bg-grcblue-500/25 blur-3xl"></div>

            <div class="relative grid gap-8 lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-center">
                <div>
                    <p class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-sky-200 ring-1 ring-inset ring-white/15">
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
                        {{ __('story.hero.eyebrow') }}
                    </p>
                    <h1 class="mt-5 text-3xl font-semibold tracking-tight sm:text-4xl">
                        {{ __('dashboard.hero.greeting', ['name' => $firstName]) }}
                    </h1>
                    <p class="mt-3 max-w-2xl text-sm leading-6 text-slate-300 sm:text-base">
                        {{ __('story.hero.lead') }}
                    </p>

                    <div class="mt-6 flex flex-wrap gap-3">
                        @if ($links['findings'] !== null)
                            <a href="{{ $links['findings'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                                {{ __('dashboard.hero.review_findings') }}
                                @if ($open_findings > 0)
                                    <span class="rounded-md bg-rose-100 px-1.5 py-0.5 text-xs font-semibold text-rose-700">{{ number_format($open_findings) }}</span>
                                @endif
                            </a>
                        @endif
                        <a href="{{ $links['matrix'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                            {{ __('dashboard.hero.open_matrix') }}
                        </a>
                        <a href="{{ $links['estate'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                            {{ __('pages.estate.open') }}
                        </a>
                        @if ($links['evidence'] !== null)
                            <a href="{{ $links['evidence'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                                {{ __('dashboard.hero.open_evidence') }}
                            </a>
                        @endif
                    </div>

                    <div class="mt-7 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs text-slate-400">
                        <span>{{ __('dashboard.hero.signed_in_as', ['role' => $role]) }}</span>
                        @if ($evidence !== null)
                            <span aria-hidden="true">·</span>
                            <span>{{ number_format($evidence['records']) }} {{ __('dashboard.evidence.records') }}</span>
                        @endif
                        @foreach ($integrity as $ledger)
                            @if ($ledger['status'] !== null)
                                <span aria-hidden="true">·</span>
                                <span class="inline-flex items-center gap-1.5">
                                    <span @class([
                                        'h-1.5 w-1.5 rounded-full',
                                        'bg-emerald-400' => $ledger['status']->value === 'pass',
                                        'bg-amber-400' => $ledger['status']->value === 'warn',
                                        'bg-rose-400' => $ledger['status']->value === 'fail',
                                    ])></span>
                                    {{ $ledger['label'] }}: {{ $ledger['status']->getLabel() }}
                                </span>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- Assurance score --}}
                <div class="rounded-2xl bg-white/[0.07] p-5 ring-1 ring-inset ring-white/15 backdrop-blur">
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-sm font-medium text-slate-200">{{ __('dashboard.hero.assurance') }}</p>
                        @if ($assurance !== null)
                            <span class="rounded-full bg-white/10 px-2 py-0.5 text-[11px] font-medium text-slate-300">{{ $assurance['framework'] }}</span>
                        @endif
                    </div>

                    @if ($assurance !== null)
                        @php
                            $score = (int) $assurance['score'];
                            $circumference = 2 * M_PI * 42;
                            $dash = $circumference * max(0, min(100, $score)) / 100;
                            $failing = (int) ($assurance['counts']['failing'] ?? 0);
                            $ringClass = $failing > 0 ? 'text-rose-400' : ($score >= 80 ? 'text-emerald-400' : ($score >= 60 ? 'text-amber-400' : 'text-rose-400'));
                        @endphp

                        <div class="mt-3 flex items-center gap-4">
                            <div class="relative h-28 w-28 shrink-0">
                                <svg viewBox="0 0 100 100" class="h-full w-full -rotate-90" role="img" aria-label="{{ __('dashboard.hero.assurance') }}: {{ $score }} {{ __('dashboard.hero.score_of') }}">
                                    <circle cx="50" cy="50" r="42" fill="none" stroke="currentColor" stroke-width="8" class="text-white/10" />
                                    <circle cx="50" cy="50" r="42" fill="none" stroke="currentColor" stroke-width="8" stroke-linecap="round" class="{{ $ringClass }}" stroke-dasharray="{{ number_format($dash, 2, '.', '') }} {{ number_format($circumference, 2, '.', '') }}" />
                                </svg>
                                <div class="absolute inset-0 flex flex-col items-center justify-center">
                                    <span class="text-3xl font-semibold tabular-nums">{{ $score }}</span>
                                    <span class="text-[10px] uppercase tracking-wide text-slate-400">{{ __('dashboard.hero.score_of') }}</span>
                                </div>
                            </div>

                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-white">{{ $assurance['name'] }}</p>
                                <p class="mt-1 text-xs text-slate-300">
                                    {{ __('assurance.score.counts', ['reviewed' => $assurance['counts']['reviewed'], 'outcomes' => $assurance['outcomes']]) }}
                                </p>
                                @if (($assurance['counts']['failing'] ?? 0) > 0)
                                    <p class="mt-1 text-xs font-medium text-rose-300">
                                        {{ __('assurance.score.failing', ['count' => $assurance['counts']['failing']]) }}
                                    </p>
                                @endif
                                @if ($assurance['trend'] !== null)
                                    <p class="mt-1 text-xs {{ $assurance['trend']['change'] < 0 ? 'text-rose-300' : 'text-emerald-300' }}">
                                        {{ __('dashboard.hero.trend', [
                                            'change' => ($assurance['trend']['change'] >= 0 ? '+' : '').$assurance['trend']['change'],
                                            'days' => $assurance['trend']['days'],
                                        ]) }}
                                    </p>
                                @else
                                    <p class="mt-1 text-xs text-slate-400">{{ __('dashboard.hero.no_trend') }}</p>
                                @endif
                            </div>
                        </div>

                        <div class="mt-4 space-y-2">
                            @foreach (['reviewed', 'evidence', 'quality', 'automation', 'monitoring'] as $component)
                                @php
                                    $componentValue = max(0, min(100, (int) $assurance['components'][$component]['value']));
                                @endphp
                                <div class="grid grid-cols-[5.5rem_1fr_2.5rem] items-center gap-2 text-xs">
                                    <span class="text-slate-300">{{ __('assurance.score.components.'.$component) }}</span>
                                    <span class="h-1.5 overflow-hidden rounded-full bg-white/10">
                                        <span class="block h-full rounded-full bg-sky-300" style="width: {{ $componentValue }}%"></span>
                                    </span>
                                    <span class="text-right tabular-nums text-slate-200">{{ $componentValue }}%</span>
                                </div>
                            @endforeach
                        </div>

                        <p class="mt-4 text-[11px] leading-4 text-slate-400">{{ __('dashboard.hero.assurance_help') }}</p>
                    @else
                        <div class="mt-4 rounded-xl bg-white/5 p-4">
                            <p class="text-sm font-medium text-white">{{ __('dashboard.hero.no_score') }}</p>
                            <p class="mt-1 text-xs leading-5 text-slate-300">{{ __('dashboard.hero.no_score_help') }}</p>
                            <a href="{{ $links['matrix'] }}" class="mt-3 inline-flex text-xs font-medium text-sky-300 hover:text-sky-200">
                                {{ __('dashboard.hero.open_matrix') }} →
                            </a>
                        </div>
                    @endif
                </div>
            </div>
        </section>

        @if (isset($command_centre))
            @include('filament.pages.partials.command-centre', ['commandCentre' => $command_centre])
        @endif

        {{-- Pillars --}}
        <section aria-labelledby="engine-pillars-heading">
            <div class="mb-3">
                <h2 id="engine-pillars-heading" class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.pillars') }}</h2>
            </div>
            <div class="grid gap-4 md:grid-cols-3">
                @foreach ($pillars as $pillar)
                    <article class="relative flex flex-col overflow-hidden rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                        <div aria-hidden="true" class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-grcblue-500 to-sky-400"></div>
                        <div class="flex items-center gap-3">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-primary-600 dark:bg-white/5 dark:text-primary-400">
                                <x-filament::icon :icon="$pillar['icon']" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $pillar['label'] }}</h3>
                        </div>
                        <p class="mt-3 text-sm font-medium text-gray-800 dark:text-gray-200">{{ $pillar['summary'] }}</p>
                        <p class="mt-1 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $pillar['body'] }}</p>

                        @if ($pillar['count'] !== null)
                            <div class="mt-4 flex items-baseline gap-2">
                                <span class="text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($pillar['count']) }}</span>
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $pillar['count_label'] }}</span>
                            </div>
                        @endif

                        @if ($pillar['url'] !== null)
                            <div class="mt-auto pt-4">
                                <a href="{{ $pillar['url'] }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                    {{ $pillar['action'] }} →
                                </a>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>

        @if ($first_run)
            <section class="rounded-2xl border border-dashed border-gray-300 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-start gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-primary-600 dark:bg-white/5 dark:text-primary-400">
                        <x-filament::icon icon="heroicon-o-play-circle" class="h-5 w-5" aria-hidden="true" />
                    </span>
                    <div>
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('story.first_run.title') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ __('story.first_run.body') }}</p>
                    </div>
                </div>
                <ol class="mt-4 grid gap-3 text-sm leading-6 text-gray-600 md:grid-cols-3 dark:text-gray-300">
                    @foreach (['compliance', 'testing', 'verification'] as $index => $step)
                        <li class="flex items-start gap-3 rounded-xl bg-gray-50 p-3 dark:bg-white/5">
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-white text-xs font-semibold text-primary-600 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:text-primary-400 dark:ring-white/10">{{ $index + 1 }}</span>
                            <span>{{ __('story.first_run.steps.'.$step) }}</span>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif

        {{-- Security outcomes --}}
        <section aria-labelledby="security-outcomes-heading">
            <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h2 id="security-outcomes-heading" class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('outcomes.title') }}</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('outcomes.subtitle') }}</p>
                </div>
                <a href="{{ $links['matrix'] }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                    {{ __('assurance.navigation.label') }} →
                </a>
            </div>

            @if (count($outcomes) === 0)
                <div class="rounded-2xl bg-white p-6 text-sm text-gray-600 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/10">
                    {{ __('outcomes.no_source') }}
                </div>
            @else
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach ($outcomes as $key => $metric)
                        @php
                            $definition = $outcome_definitions[$key] ?? [];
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
                        <article class="flex flex-col rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                            <div class="flex items-start justify-between gap-3">
                                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ __('outcomes.metrics.'.$key.'.label') }}
                                </h3>
                                <x-filament::badge :color="$metric->status->getColor()">
                                    {{ $metric->status->getLabel() }}
                                </x-filament::badge>
                            </div>

                            <div class="mt-4 flex items-baseline gap-2">
                                <span class="text-3xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $display }}</span>
                                @if ($metric->numerator !== null && $metric->denominator !== null)
                                    <span class="text-sm tabular-nums text-gray-500 dark:text-gray-400">
                                        {{ $metric->numerator }} / {{ $metric->denominator }}
                                    </span>
                                @endif
                            </div>

                            <p class="mt-2 text-sm leading-6 text-gray-600 dark:text-gray-300">
                                {{ __('outcomes.metrics.'.$key.'.business', $replacements) }}
                            </p>

                            <div class="mt-3 flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                @if ($metric->stale)
                                    <span class="rounded-md bg-warning-50 px-2 py-1 font-medium text-warning-700 dark:bg-warning-950 dark:text-warning-300">
                                        {{ __('outcomes.stale') }}
                                    </span>
                                @endif
                                @if (count($metric->sourceKeys) > 0)
                                    <span>{{ __('outcomes.sources') }}: {{ collect($metric->sourceKeys)->map(fn ($source) => __('outcomes.source.'.$source))->join(', ') }}</span>
                                @endif
                                @if ($metric->asOf !== null)
                                    <span>{{ __('outcomes.as_of', ['time' => $metric->asOf->format('j M Y H:i')]) }}</span>
                                @endif
                            </div>

                            @if ($actionUrl !== null)
                                <div class="mt-auto pt-4">
                                    <a href="{{ $actionUrl }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                        {{ __('outcomes.metrics.'.$key.'.action') }} →
                                    </a>
                                </div>
                            @endif

                            <details class="mt-3 border-t border-gray-100 pt-3 text-xs text-gray-600 dark:border-white/10 dark:text-gray-300">
                                <summary class="cursor-pointer font-medium text-gray-700 dark:text-gray-200">{{ __('outcomes.technical') }}</summary>
                                <p class="mt-2 leading-5">{{ __('outcomes.metrics.'.$key.'.technical') }}</p>
                            </details>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Detection efficacy --}}
        @if (($detection ?? null) !== null && ($links['detection'] ?? null) !== null)
            @php
                $detectionReport = $detection['report'];
                $detectionMetrics = $detectionReport['detection'];
                $detectionInvestigation = $detectionReport['investigation'];
                $detectionResponse = $detectionReport['response'];
                $detectionBdi = $detectionReport['behavioural_detection_integrity'];
                $detectionPercent = fn (?float $value): string => $value === null
                    ? __('detection.unknown')
                    : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
            @endphp
            <section aria-labelledby="detection-efficacy-heading">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <h2 id="detection-efficacy-heading" class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('detection.dashboard.title') }}</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('detection.dashboard.description') }}</p>
                    </div>
                    <a href="{{ $links['detection'] }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                        {{ __('detection.dashboard.open') }} &rarr;
                    </a>
                </div>
                @if ($detectionMetrics['tested_behaviours'] === 0)
                    <div class="rounded-2xl bg-white p-6 text-sm text-gray-600 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/10">
                        {{ __('detection.dashboard.no_tests') }}
                    </div>
                @else
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <x-grc.stat-card
                            :label="__('detection.dashboard.coverage')"
                            :value="$detectionPercent($detectionMetrics['validated_behavioural_detection_coverage_percent'])"
                            :detail="__('detection.stats.coverage_detail', ['detected' => $detectionMetrics['detected'], 'finalised' => $detectionMetrics['finalised_tests']])"
                            :tone="$detectionMetrics['validated_behavioural_detection_coverage_percent'] === null ? 'neutral' : ($detectionMetrics['validated_behavioural_detection_coverage_percent'] >= 80 ? 'success' : 'warning')"
                            icon="heroicon-o-eye"
                        />
                        <x-grc.stat-card
                            :label="__('detection.dashboard.missed')"
                            :value="$detectionPercent($detectionMetrics['missed_detection_rate_percent'])"
                            :detail="__('detection.stats.missed_detail', ['missed' => $detectionMetrics['missed'], 'partial' => $detectionMetrics['partial']])"
                            :tone="$detectionMetrics['missed'] > 0 ? 'danger' : ($detectionMetrics['finalised_tests'] > 0 ? 'success' : 'neutral')"
                            icon="heroicon-o-exclamation-triangle"
                        />
                        <x-grc.stat-card
                            :label="__('detection.dashboard.context')"
                            :value="$detectionPercent($detectionInvestigation['context_completeness_percent'])"
                            :detail="__('detection.stats.context_detail', ['complete' => $detectionInvestigation['context_complete'], 'assessed' => $detectionInvestigation['context_assessed']])"
                            :tone="$detectionInvestigation['context_completeness_percent'] === null ? 'neutral' : ($detectionInvestigation['context_completeness_percent'] >= 80 ? 'success' : 'warning')"
                            icon="heroicon-o-identification"
                        />
                        <x-grc.stat-card
                            :label="__('detection.dashboard.response')"
                            :value="$detectionPercent($detectionResponse['response_effectiveness_rate_percent'])"
                            :detail="$detectionResponse['containment_attempts'] > 0
                                ? __('detection.stats.response_detail', ['effective' => $detectionResponse['effective_verified'], 'attempts' => $detectionResponse['containment_attempts']])
                                : __('detection.stats.no_attempts')"
                            :tone="$detectionResponse['response_effectiveness_rate_percent'] === null ? 'neutral' : ($detectionResponse['response_effectiveness_rate_percent'] >= 80 ? 'success' : 'warning')"
                            icon="heroicon-o-shield-check"
                        />
                    </div>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('detection.scope.tested_only') }}
                        {{ __('detection.actions.dashboard_bdi') }}: {{ $detectionPercent($detectionBdi['composite_percent']) }}.
                    </p>
                @endif
            </section>
        @endif

        {{-- Your work and needs attention --}}
        <div class="grid gap-4 xl:grid-cols-2">
            <section class="flex flex-col rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.your_work') }}</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('dashboard.sections.your_work_sub') }}</p>
                    </div>
                    <a href="{{ \App\Filament\Pages\ToDo::getUrl() }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                        {{ __('dashboard.sections.view_all') }} →
                    </a>
                </div>

                <div class="mt-4 space-y-2">
                    @foreach ($queue as $item)
                        <a href="{{ $item['url'] }}" class="flex items-center gap-3 rounded-xl px-3 py-3 ring-1 ring-transparent transition hover:bg-gray-50 hover:ring-gray-950/5 dark:hover:bg-white/5 dark:hover:ring-white/10">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                <x-filament::icon :icon="$item['icon']" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $item['hint'] }}</span>
                            </span>
                            <span @class([
                                'rounded-full px-2.5 py-1 text-xs font-semibold tabular-nums',
                                'bg-amber-50 text-amber-700 dark:bg-amber-400/10 dark:text-amber-300' => $item['count'] > 0,
                                'bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-400' => $item['count'] === 0,
                            ])>{{ number_format($item['count']) }}</span>
                            <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 shrink-0 text-gray-400" aria-hidden="true" />
                        </a>
                    @endforeach
                </div>

                <div class="mt-5 border-t border-gray-100 pt-4 dark:border-white/10">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.todo') }}</h3>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('dashboard.sections.todo_sub') }}</p>

                    @if (count($todo_items) === 0)
                        <div class="mt-3 flex items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5 text-emerald-500" aria-hidden="true" />
                            {{ __('dashboard.sections.no_todo') }}
                        </div>
                    @else
                        <ul class="mt-3 divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($todo_items as $todo)
                                <li class="py-2.5">
                                    <a href="{{ $todo['url'] }}" class="group flex items-start justify-between gap-3">
                                        <span class="min-w-0">
                                            <span class="block truncate text-sm font-medium text-gray-950 group-hover:text-primary-600 dark:text-white dark:group-hover:text-primary-400">{{ $todo['title'] }}</span>
                                            <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ $todo['details'] }}</span>
                                        </span>
                                        <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">
                                            @if ($todo['due_at'] !== null)
                                                {{ $todo['due_at']->format('j M') }}
                                            @endif
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>

            <section class="flex flex-col rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.attention') }}</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('dashboard.sections.attention_sub') }}</p>
                </div>

                @php
                    $activeAttention = array_values(array_filter($attention, fn (array $item): bool => $item['count'] > 0));
                @endphp

                @if (count($activeAttention) === 0)
                    <div class="mt-6 flex flex-1 flex-col items-center justify-center rounded-xl bg-emerald-50/60 p-6 text-center dark:bg-emerald-400/5">
                        <span class="flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-400/10 dark:text-emerald-300">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <p class="mt-3 text-sm font-medium text-gray-900 dark:text-white">{{ __('dashboard.sections.all_clear') }}</p>
                    </div>
                @else
                    <div class="mt-4 space-y-2">
                        @foreach ($activeAttention as $item)
                            <a href="{{ $item['url'] }}" class="flex items-center gap-3 rounded-xl border px-3 py-2.5 transition hover:shadow-sm @if ($item['tone'] === 'danger') border-rose-200/70 bg-rose-50/50 dark:border-rose-400/20 dark:bg-rose-400/5 @else border-amber-200/70 bg-amber-50/50 dark:border-amber-400/20 dark:bg-amber-400/5 @endif">
                                <span @class([
                                    'flex h-9 w-9 shrink-0 items-center justify-center rounded-lg',
                                    'bg-rose-100 text-rose-600 dark:bg-rose-400/10 dark:text-rose-300' => $item['tone'] === 'danger',
                                    'bg-amber-100 text-amber-600 dark:bg-amber-400/10 dark:text-amber-300' => $item['tone'] !== 'danger',
                                ])>
                                    <x-filament::icon :icon="$item['icon']" class="h-4 w-4" aria-hidden="true" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $item['hint'] }}</span>
                                </span>
                                <span @class([
                                    'rounded-full px-2.5 py-1 text-xs font-semibold tabular-nums',
                                    'bg-rose-100 text-rose-700 dark:bg-rose-400/10 dark:text-rose-300' => $item['tone'] === 'danger',
                                    'bg-amber-100 text-amber-700 dark:bg-amber-400/10 dark:text-amber-300' => $item['tone'] !== 'danger',
                                ])>{{ number_format($item['count']) }}</span>
                                <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 shrink-0 text-gray-400" aria-hidden="true" />
                            </a>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        {{-- Effectiveness and evidence --}}
        <div class="grid gap-4 lg:grid-cols-3">
            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.controls_effectiveness') }}</h2>
                    @if ($links['controls'] !== null)
                        <a href="{{ $links['controls'] }}" class="text-xs font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ __('dashboard.sections.open') }} →</a>
                    @endif
                </div>

                @if ($controls['total'] === 0)
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('dashboard.empty.controls') }}</p>
                @else
                    @php
                        $controlTotal = max(1, $controls['total']);
                    @endphp
                    <div class="mt-4 flex h-2.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                        @foreach (['effective' => 'bg-emerald-500', 'partial' => 'bg-amber-400', 'ineffective' => 'bg-rose-500', 'unknown' => 'bg-gray-400'] as $segment => $color)
                            <span class="{{ $color }}" style="width: {{ $controls[$segment] / $controlTotal * 100 }}%"></span>
                        @endforeach
                    </div>
                    <dl class="mt-4 grid grid-cols-2 gap-2 text-xs">
                        @foreach (['effective' => 'bg-emerald-500', 'partial' => 'bg-amber-400', 'ineffective' => 'bg-rose-500', 'unknown' => 'bg-gray-400'] as $segment => $color)
                            <div class="flex items-center justify-between gap-2 rounded-lg bg-gray-50 px-2.5 py-1.5 dark:bg-white/5">
                                <dt class="flex items-center gap-1.5 text-gray-600 dark:text-gray-300">
                                    <span class="h-2 w-2 rounded-full {{ $color }}"></span>
                                    {{ __('widgets.controls_stats.'.$segment) }}
                                </dt>
                                <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($controls[$segment]) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.implementations_effectiveness') }}</h2>
                    <a href="{{ url('/app/implementations') }}" class="text-xs font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ __('dashboard.sections.open') }} →</a>
                </div>

                @if ($implementations['total'] === 0)
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('dashboard.empty.implementations') }}</p>
                @else
                    @php
                        $implementationTotal = max(1, $implementations['total']);
                    @endphp
                    <div class="mt-4 flex h-2.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                        @foreach (['effective' => 'bg-emerald-500', 'partial' => 'bg-amber-400', 'ineffective' => 'bg-rose-500', 'unknown' => 'bg-gray-400'] as $segment => $color)
                            <span class="{{ $color }}" style="width: {{ $implementations[$segment] / $implementationTotal * 100 }}%"></span>
                        @endforeach
                    </div>
                    <dl class="mt-4 grid grid-cols-2 gap-2 text-xs">
                        @foreach (['effective' => 'bg-emerald-500', 'partial' => 'bg-amber-400', 'ineffective' => 'bg-rose-500', 'unknown' => 'bg-gray-400'] as $segment => $color)
                            <div class="flex items-center justify-between gap-2 rounded-lg bg-gray-50 px-2.5 py-1.5 dark:bg-white/5">
                                <dt class="flex items-center gap-1.5 text-gray-600 dark:text-gray-300">
                                    <span class="h-2 w-2 rounded-full {{ $color }}"></span>
                                    {{ __('widgets.implementations_stats.'.$segment) }}
                                </dt>
                                <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($implementations[$segment]) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.evidence_integrity') }}</h2>

                @if ($evidence !== null)
                    <div class="mt-4 flex items-baseline gap-2">
                        <span class="text-3xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($evidence['records']) }}</span>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('dashboard.evidence.records') }}</span>
                    </div>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        @if ($evidence['last_collected'] !== null)
                            {{ __('dashboard.evidence.last_collected', ['time' => $evidence['last_collected']]) }}
                        @else
                            {{ __('dashboard.evidence.no_evidence') }}
                        @endif
                    </p>
                @endif

                <dl class="mt-4 grid grid-cols-2 gap-2 text-xs">
                    <div class="rounded-lg bg-gray-50 px-2.5 py-2 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('dashboard.evidence.failed_checks') }}</dt>
                        <dd class="mt-1 text-base font-semibold tabular-nums {{ $failed_checks > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($failed_checks) }}</dd>
                    </div>
                    <div class="rounded-lg bg-gray-50 px-2.5 py-2 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('dashboard.evidence.unknown_checks') }}</dt>
                        <dd class="mt-1 text-base font-semibold tabular-nums {{ $unknown_checks > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($unknown_checks) }}</dd>
                    </div>
                </dl>

                <div class="mt-4 rounded-xl border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-white/5">
                    <div class="flex items-center justify-between gap-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            {{ __('integrity.widget.title') }}
                        </p>
                        <x-filament::badge :color="$integrity_overall['color']">
                            {{ $integrity_overall['value'] }}
                        </x-filament::badge>
                    </div>
                    <p class="mt-1.5 text-xs leading-5 text-gray-600 dark:text-gray-300">
                        {{ $integrity_overall['description'] }}
                    </p>
                </div>

                <div class="mt-3 space-y-2">
                    @foreach ($integrity as $ledger)
                        <div class="flex items-center justify-between gap-3 rounded-lg bg-gray-50 px-2.5 py-2 text-xs dark:bg-white/5">
                            <div class="min-w-0">
                                <p class="font-medium text-gray-900 dark:text-white">{{ $ledger['label'] }}</p>
                                <p class="mt-0.5 text-gray-500 dark:text-gray-400">
                                    @if ($ledger['checked_at'] !== null)
                                        {{ __('dashboard.evidence.verified', ['time' => $ledger['checked_at']]) }}
                                    @else
                                        {{ __('dashboard.evidence.never_verified') }}
                                    @endif
                                </p>
                            </div>
                            @if ($ledger['status'] !== null)
                                <x-filament::badge :color="$ledger['status']->getColor()">
                                    {{ $ledger['status']->getLabel() }}
                                </x-filament::badge>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        </div>

        {{-- Findings and audits --}}
        <div class="grid gap-4 xl:grid-cols-2">
            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.open_findings') }}</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('dashboard.sections.open_findings_sub') }}</p>
                    </div>
                    @if ($links['findings'] !== null)
                        <a href="{{ $links['findings'] }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ __('dashboard.sections.view_all') }} →</a>
                    @endif
                </div>

                @if (count($findings) === 0)
                    <div class="mt-6 flex flex-col items-center justify-center rounded-xl bg-emerald-50/60 p-6 text-center dark:bg-emerald-400/5">
                        <span class="flex h-10 w-10 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-400/10 dark:text-emerald-300">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <p class="mt-2 text-sm font-medium text-gray-900 dark:text-white">{{ __('dashboard.sections.no_findings') }}</p>
                    </div>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-white/10">
                        @foreach ($findings as $finding)
                            @php
                                $overdue = $finding->due_at !== null && $finding->due_at->isPast();
                            @endphp
                            <li class="py-3">
                                <a href="{{ \App\Filament\Resources\FindingResource::getUrl('view', ['record' => $finding]) }}" class="group flex items-start gap-3">
                                    <span class="mt-0.5 shrink-0">
                                        <x-filament::badge :color="$finding->severity->getColor()">{{ $finding->severity->getLabel() }}</x-filament::badge>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium text-gray-950 group-hover:text-primary-600 dark:text-white dark:group-hover:text-primary-400">{{ $finding->title }}</span>
                                        <span class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-gray-500 dark:text-gray-400">
                                            @if ($finding->control !== null)
                                                <span class="font-mono">{{ $finding->control->code }}</span>
                                            @endif
                                            <span>{{ $finding->owner?->name ?? __('dashboard.sections.unassigned') }}</span>
                                            @if ($finding->due_at !== null)
                                                <span @class(['font-medium', 'text-rose-600 dark:text-rose-400' => $overdue])>
                                                    {{ $overdue ? __('dashboard.sections.overdue') : __('dashboard.sections.due', ['date' => $finding->due_at->format('j M')]) }}
                                                </span>
                                            @endif
                                        </span>
                                    </span>
                                    <x-filament::badge :color="$finding->status->getColor()">{{ $finding->status->getLabel() }}</x-filament::badge>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('dashboard.sections.audits') }}</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('dashboard.sections.audits_sub') }}</p>
                    </div>
                    @if ($links['audits'] !== null)
                        <a href="{{ $links['audits'] }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ __('dashboard.sections.view_all') }} →</a>
                    @endif
                </div>

                @if (count($audits) === 0)
                    <div class="mt-6 flex flex-col items-center justify-center rounded-xl bg-gray-50 p-6 text-center dark:bg-white/5">
                        <span class="flex h-10 w-10 items-center justify-center rounded-full bg-white text-gray-400 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                            <x-filament::icon icon="heroicon-o-clipboard-document-list" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <p class="mt-2 text-sm font-medium text-gray-900 dark:text-white">{{ __('dashboard.sections.no_audits') }}</p>
                    </div>
                @else
                    <ul class="mt-4 divide-y divide-gray-100 dark:divide-white/10">
                        @foreach ($audits as $audit)
                            <li class="py-3">
                                <a href="{{ route('filament.app.resources.audits.view', $audit) }}" class="group flex items-center gap-3">
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-300">
                                        <x-filament::icon icon="heroicon-o-clipboard-document-check" class="h-4 w-4" aria-hidden="true" />
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium text-gray-950 group-hover:text-primary-600 dark:text-white dark:group-hover:text-primary-400">{{ $audit->title }}</span>
                                        <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">
                                            @if ($audit->manager !== null)
                                                {{ $audit->manager->name }}{{ $audit->manager->trashed() ? ' ('.__('dashboard.sections.deactivated').')' : '' }}
                                            @else
                                                {{ __('dashboard.sections.unassigned') }}
                                            @endif
                                            · {{ $audit->updated_at?->diffForHumans() }}
                                        </span>
                                    </span>
                                    <x-filament::badge :color="$audit->status->getColor()">{{ $audit->status->getLabel() }}</x-filament::badge>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    </div>
</x-filament-panels::page>
