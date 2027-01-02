<x-filament-panels::page>
    @php
        $signalTone = [
            'validated' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-300',
            'automated' => 'bg-sky-50 text-sky-700 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-300',
            'monitored' => 'bg-violet-50 text-violet-700 ring-violet-600/20 dark:bg-violet-500/10 dark:text-violet-300',
            'multi_source' => 'bg-amber-50 text-amber-800 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300',
            'multi_framework' => 'bg-cyan-50 text-cyan-700 ring-cyan-600/20 dark:bg-cyan-500/10 dark:text-cyan-300',
            'tested' => 'bg-rose-50 text-rose-700 ring-rose-600/20 dark:bg-rose-500/10 dark:text-rose-300',
        ];
        $priorityTone = [
            'high' => 'bg-rose-50 text-rose-700 ring-rose-600/20 dark:bg-rose-500/10 dark:text-rose-300',
            'medium' => 'bg-amber-50 text-amber-800 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300',
            'low' => 'bg-gray-100 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-300',
        ];
        $priorityKey = static fn (int $priority): string => match ($priority) {
            1 => 'high',
            2 => 'medium',
            default => 'low',
        };
    @endphp

    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('beyond_baseline.eyebrow')"
            :title="__('beyond_baseline.title')"
            :description="__('beyond_baseline.intro')"
            icon="heroicon-o-sparkles"
        />

        <x-grc.card :description="__('beyond_baseline.framework.help')">
            <div class="max-w-xl">
                <label for="beyond-framework" class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">
                    {{ __('beyond_baseline.framework.label') }}
                </label>

                <x-filament::input.wrapper>
                    <x-filament::input.select id="beyond-framework" wire:model.live="framework">
                        @forelse ($frameworks as $code => $name)
                            <option value="{{ $code }}" @selected($framework === $code)>{{ $name }}</option>
                        @empty
                            <option value="">{{ __('assurance.framework.none') }}</option>
                        @endforelse
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        </x-grc.card>

        @if (! $report || $report['outcomes'] === 0)
            <x-grc.empty-state
                icon="heroicon-o-sparkles"
                :title="__('beyond_baseline.empty.heading')"
                :description="__('beyond_baseline.empty.description')"
                :action-label="__('beyond_baseline.empty.action')"
                :action-url="\App\Filament\Pages\FrameworkMatrix::getUrl()"
            />
        @else
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <x-grc.stat-card
                    :label="__('beyond_baseline.stats.beyond')"
                    :value="$report['counts']['beyond_baseline'].'/'.$report['outcomes']"
                    :detail="__('beyond_baseline.stats.beyond_detail', ['percent' => $report['coverage_percent']])"
                    :tone="$report['counts']['beyond_baseline'] > 0 ? 'success' : 'neutral'"
                    icon="heroicon-o-sparkles"
                />
                <x-grc.stat-card
                    :label="__('beyond_baseline.stats.validated')"
                    :value="number_format($report['counts']['validated'])"
                    :detail="__('beyond_baseline.stats.validated_detail')"
                    tone="success"
                    icon="heroicon-o-check-badge"
                />
                <x-grc.stat-card
                    :label="__('beyond_baseline.stats.automated')"
                    :value="number_format($report['counts']['automated'])"
                    :detail="__('beyond_baseline.stats.automated_detail')"
                    tone="accent"
                    icon="heroicon-o-cpu-chip"
                />
                <x-grc.stat-card
                    :label="__('beyond_baseline.stats.monitored')"
                    :value="number_format($report['counts']['monitored'])"
                    :detail="__('beyond_baseline.stats.monitored_detail')"
                    tone="accent"
                    icon="heroicon-o-eye"
                />
                <x-grc.stat-card
                    :label="__('beyond_baseline.stats.tested')"
                    :value="number_format($report['counts']['tested'])"
                    :detail="__('beyond_baseline.stats.tested_detail')"
                    icon="heroicon-o-beaker"
                />
            </div>

            <x-grc.card
                :title="__('beyond_baseline.legend.heading')"
                :description="__('beyond_baseline.legend.description')"
                icon="heroicon-o-signal"
            >
                <div class="flex flex-wrap gap-2">
                    @foreach (['validated', 'automated', 'monitored', 'multi_source', 'multi_framework', 'tested'] as $signal)
                        <span class="inline-flex items-center rounded-full px-3 py-1 text-xs font-medium ring-1 ring-inset {{ $signalTone[$signal] }}"
                              title="{{ __('beyond_baseline.signals.'.$signal.'_help') }}">
                            {{ __('beyond_baseline.signals.'.$signal) }}
                        </span>
                    @endforeach
                </div>
            </x-grc.card>

            @if ($report['entries'] === [])
                <x-grc.empty-state
                    icon="heroicon-o-signal"
                    :title="__('beyond_baseline.no_entries.heading')"
                    :description="__('beyond_baseline.no_entries.description')"
                    :action-label="__('beyond_baseline.actions.matrix')"
                    :action-url="\App\Filament\Pages\FrameworkMatrix::getUrl(['framework' => $selectedFramework])"
                />
            @else
                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach ($report['entries'] as $entry)
                        <article class="relative flex flex-col overflow-hidden rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                            <div aria-hidden="true" class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-emerald-400 via-sky-400 to-violet-500"></div>

                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <a href="{{ \App\Filament\Pages\AssuranceOutcome::getUrl(['code' => $entry['code']]) }}"
                                       class="font-mono text-xs font-semibold text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                        {{ $entry['code'] }}
                                    </a>
                                    <h3 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ $entry['name'] }}</h3>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $entry['category'] }}</p>
                                </div>
                                <span class="rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset {{ $priorityTone[$priorityKey((int) $entry['priority'])] }}">
                                    {{ __('beyond_baseline.priority.'.$priorityKey((int) $entry['priority'])) }}
                                </span>
                            </div>

                            <div class="mt-4 flex flex-wrap gap-2">
                                @foreach ($entry['signals'] as $signal)
                                    <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset {{ $signalTone[$signal] }}"
                                          title="{{ __('beyond_baseline.signals.'.$signal.'_help') }}">
                                        {{ __('beyond_baseline.signals.'.$signal) }}
                                    </span>
                                @endforeach
                            </div>

                            <dl class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
                                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                                    <dt class="text-[11px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('beyond_baseline.entries.controls') }}</dt>
                                    <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($entry['controls']) }}</dd>
                                </div>
                                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                                    <dt class="text-[11px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('beyond_baseline.entries.evidence') }}</dt>
                                    <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($entry['evidence']) }}</dd>
                                </div>
                                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                                    <dt class="text-[11px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('beyond_baseline.entries.sources') }}</dt>
                                    <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($entry['sources']) }}</dd>
                                </div>
                                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                                    <dt class="text-[11px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('beyond_baseline.entries.types') }}</dt>
                                    <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($entry['types']) }}</dd>
                                </div>
                            </dl>

                            <div class="mt-4 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                                <span>{{ __('beyond_baseline.entries.frameworks', ['count' => $entry['framework_count']]) }}</span>
                                @if ($entry['latest_evidence_at'])
                                    <span>{{ __('beyond_baseline.entries.latest', ['date' => \Illuminate\Support\Carbon::parse($entry['latest_evidence_at'])->format('Y-m-d')]) }}</span>
                                @endif
                                <a href="{{ \App\Filament\Pages\AssuranceOutcome::getUrl(['code' => $entry['code']]) }}"
                                   class="font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                    {{ __('beyond_baseline.entries.open') }} &rarr;
                                </a>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            <div class="rounded-2xl border border-sky-200 bg-sky-50 px-4 py-3 text-xs leading-5 text-sky-900 dark:border-sky-500/30 dark:bg-sky-500/10 dark:text-sky-200">
                {{ __('beyond_baseline.disclaimer') }}
            </div>
        @endif
    </div>
</x-filament-panels::page>
