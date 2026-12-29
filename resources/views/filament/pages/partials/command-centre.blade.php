@php
    $cc = $commandCentre;
    $services = $cc['services'];
    $conversations = $cc['conversations'];
    $catalog = $cc['catalog'];
    $sqlCompliance = $cc['sql_compliance'] ?? ['summary' => [], 'url' => $cc['links']['sql_compliance'] ?? null];
    $posture = $cc['posture'];
    $dlp = $cc['dlp'];
    $policy = $cc['policy'];
    $zeroTrust = $cc['zero_trust'];
    $queue = $cc['queue'];
    $links = $cc['links'];

    $healthy = collect($services)->filter(fn ($s) => $s['status'] === 'healthy' && ! $s['stale'])->count();
    $degraded = collect($services)->filter(fn ($s) => $s['status'] === 'degraded')->count();
    $down = collect($services)->filter(fn ($s) => $s['status'] === 'down')->count();
    $stale = collect($services)->filter(fn ($s) => $s['stale'])->count();
    $serviceCount = count($services);

    $decision = fn (string $action): array => $policy['decisions'][$action] ?? [
        'allowed' => false,
        'reason' => 'unknown_action',
        'reason_label' => __('command_centre.reasons.unknown_action'),
        'rule' => 'pbac',
        'rule_label' => __('command_centre.model.pbac'),
        'obligations' => [],
    ];
    $statusTone = fn (string $status, bool $isStale): string => match (true) {
        $isStale => 'warning',
        $status === 'healthy' => 'success',
        $status === 'degraded' => 'warning',
        $status === 'down' => 'danger',
        default => 'gray',
    };
    $severityTone = fn (string $severity): string => match ($severity) {
        'critical' => 'danger',
        'warning' => 'warning',
        default => 'gray',
    };
@endphp

<section aria-labelledby="command-centre-heading" class="flex flex-col gap-5">
    <div class="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
        <div class="max-w-4xl">
            <p class="inline-flex items-center gap-2 rounded-full bg-slate-900 px-3 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-sky-200">
                <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
                {{ __('command_centre.eyebrow') }}
            </p>
            <h2 id="command-centre-heading" class="mt-3 text-2xl font-semibold tracking-tight text-gray-950 dark:text-white">{{ __('command_centre.title') }}</h2>
            <p class="mt-1.5 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ __('command_centre.description') }}</p>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <x-filament::badge color="info">{{ __('command_centre.policy.current_role', ['role' => $policy['role']]) }}</x-filament::badge>
                <x-filament::badge :color="$policy['mfa'] ? 'success' : 'warning'">
                    {{ $policy['mfa'] ? __('command_centre.policy.mfa_enrolled') : __('command_centre.policy.mfa_missing') }}
                </x-filament::badge>
                <x-filament::badge color="gray">{{ __('command_centre.model.rbac') }} + {{ __('command_centre.model.abac') }} + {{ __('command_centre.model.pbac') }} + {{ __('command_centre.model.sod') }}</x-filament::badge>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @foreach ([
                'probe_services' => ['method' => 'probeServices', 'label' => __('command_centre.actions_bar.refresh')],
                'run_validation' => ['method' => 'runValidation', 'label' => __('command_centre.actions_bar.validate')],
                'run_collection' => ['method' => 'runEvidenceCollection', 'label' => __('command_centre.actions_bar.collect')],
                'sync_openbao' => ['method' => 'syncOpenBao', 'label' => __('command_centre.actions_bar.sync_openbao')],
            ] as $actionKey => $button)
                @php
                    $actionDecision = $decision($actionKey);
                @endphp
                @if ($actionDecision['allowed'])
                    <button
                        type="button"
                        wire:click="{{ $button['method'] }}"
                        wire:loading.attr="disabled"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-gray-900 px-3 py-2 text-xs font-semibold text-white shadow-sm hover:bg-gray-800 disabled:cursor-wait disabled:opacity-60 dark:bg-white dark:text-gray-900 dark:hover:bg-gray-100"
                    >
                        {{ $button['label'] }}
                    </button>
                @else
                    <button
                        type="button"
                        disabled
                        title="{{ $actionDecision['reason_label'] }}"
                        class="inline-flex cursor-not-allowed items-center gap-1.5 rounded-lg bg-gray-100 px-3 py-2 text-xs font-semibold text-gray-500 opacity-80 dark:bg-white/5 dark:text-gray-400"
                    >
                        <x-filament::icon icon="heroicon-o-lock-closed" class="h-3.5 w-3.5" aria-hidden="true" />
                        {{ $button['label'] }}
                    </button>
                @endif
            @endforeach
            <a href="{{ $links['estate'] }}" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
                {{ __('command_centre.actions_bar.open_estate') }}
            </a>
            <a href="{{ $links['api_conversations'] }}" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-2 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
                {{ __('command_centre.actions_bar.open_conversations') }}
            </a>
        </div>
    </div>

    <nav aria-label="{{ __('command_centre.nav.label') }}" class="flex flex-wrap items-center gap-2">
        <a href="#cc-zero-trust" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
            {{ __('command_centre.nav.zero_trust') }}
            <span class="tabular-nums text-grcblue-500 dark:text-grcblue-400">{{ $zeroTrust['score'] === null ? '—' : $zeroTrust['score'].'%' }}</span>
        </a>
        <a href="#cc-dlp" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
            {{ __('command_centre.nav.dlp') }}
            @if ($dlp['unreviewed'] > 0)
                <span class="rounded-md bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">{{ number_format($dlp['unreviewed']) }}</span>
            @endif
        </a>
        <a href="#cc-queue" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
            {{ __('command_centre.nav.queue') }}
            <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ count($queue) }}</span>
        </a>
        <a href="#cc-services" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
            {{ __('command_centre.nav.services') }}
            <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $serviceCount }}</span>
        </a>
        <a href="#cc-catalog" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
            {{ __('command_centre.nav.catalog') }}
        </a>
        <a href="#cc-conversations" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
            {{ __('command_centre.nav.conversations') }}
        </a>
        <a href="#cc-policy" class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
            {{ __('command_centre.nav.policy') }}
        </a>
    </nav>

    {{-- Summary cards --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
        <x-grc.stat-card
            :label="__('command_centre.stats.services')"
            :value="$healthy.' / '.$serviceCount"
            :detail="__('command_centre.stats.services_tone', ['degraded' => $degraded, 'down' => $down])"
            :tone="$down > 0 ? 'danger' : ($degraded > 0 || $healthy < $serviceCount ? 'warning' : 'success')"
            icon="heroicon-o-server-stack"
        />
        <x-grc.stat-card
            :label="__('command_centre.stats.api_calls')"
            :value="number_format($conversations['total'])"
            :detail="__('command_centre.stats.api_detail', ['failed' => $conversations['failed'], 'rate' => $conversations['success_rate'] ?? 100])"
            :tone="$conversations['failed'] > 0 ? ($conversations['success_rate'] !== null && $conversations['success_rate'] >= 95 ? 'warning' : 'danger') : 'success'"
            icon="heroicon-o-arrows-right-left"
        />
        <x-grc.stat-card
            :label="__('command_centre.stats.api_latency')"
            :value="$conversations['avg_latency'] === null ? '—' : number_format($conversations['avg_latency']).' ms'"
            :detail="__('command_centre.stats.api_latency_detail')"
            icon="heroicon-o-clock"
        />
        <x-grc.stat-card
            :label="__('command_centre.stats.findings')"
            :value="number_format($posture['open_findings'])"
            :detail="__('command_centre.stats.findings_detail', ['overdue' => $posture['overdue_findings']])"
            :tone="$posture['overdue_findings'] > 0 ? 'danger' : ($posture['open_findings'] > 0 ? 'warning' : 'success')"
            icon="heroicon-o-exclamation-triangle"
        />
        <x-grc.stat-card
            :label="__('command_centre.stats.catalog_tables')"
            :value="number_format($catalog['inventory']['tables'] ?? $catalog['summary']['tables'] ?? 0)"
            :detail="__('command_centre.stats.catalog_detail', [
                'columns' => number_format($catalog['inventory']['columns'] ?? $catalog['summary']['columns'] ?? 0),
                'owned' => $catalog['summary']['owner_percent'] ?? 0,
                'classified' => $catalog['summary']['classified_percent'] ?? 0,
            ])"
            :tone="($catalog['configured'] ?? false) && ($catalog['summary']['classified_percent'] ?? 0) >= 90 ? 'success' : 'warning'"
            icon="heroicon-o-circle-stack"
        />
        <x-grc.stat-card
            :label="__('command_centre.stats.checks')"
            :value="number_format($posture['failed_checks'])"
            :detail="__('command_centre.stats.checks_detail', ['unhealthy' => $posture['unhealthy_sources']])"
            :tone="$posture['failed_checks'] > 0 || $posture['unhealthy_sources'] > 0 ? 'warning' : 'success'"
            icon="heroicon-o-clipboard-document-check"
        />
    </div>

    {{-- Zero-trust assurance --}}
    <x-grc.card
        id="cc-zero-trust"
        class="scroll-mt-6"
        :title="__('command_centre.zero_trust.title')"
        :description="__('command_centre.zero_trust.description')"
    >
        <div class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-white/5">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.zero_trust.score') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $zeroTrust['score'] === null ? '—' : $zeroTrust['score'].'%' }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.zero_trust.covered', ['covered' => $zeroTrust['fully_covered'], 'total' => $zeroTrust['services_total']]) }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-white/5">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.zero_trust.gaps') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $zeroTrust['services_with_gaps'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400' }}">{{ $zeroTrust['services_with_gaps'] }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.zero_trust.checks', ['passed' => $zeroTrust['passed'], 'total' => $zeroTrust['total']]) }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 px-4 py-3 text-xs leading-5 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                {{ __('command_centre.zero_trust.principles') }}
            </div>
        </div>

        <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            @foreach ($zeroTrust['dimensions'] as $dimension)
                <div class="rounded-xl border border-gray-200 p-3 dark:border-white/10">
                    <div class="flex items-start justify-between gap-2">
                        <p class="text-xs font-semibold text-gray-800 dark:text-gray-200">{{ $dimension['label'] }}</p>
                        <span class="shrink-0 tabular-nums text-xs font-semibold {{ $dimension['percent'] === 100.0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}">
                            {{ $dimension['passed'] }}/{{ $dimension['total'] }}
                        </span>
                    </div>
                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10" role="img" aria-label="{{ $dimension['label'] }}: {{ $dimension['percent'] ?? 0 }}%">
                        <div class="h-full rounded-full {{ $dimension['percent'] === 100.0 ? 'bg-emerald-500' : 'bg-amber-500' }}" style="width: {{ max(0, min(100, (float) ($dimension['percent'] ?? 0))) }}%"></div>
                    </div>
                    <p class="mt-2 text-[11px] leading-4 text-gray-500 dark:text-gray-400">
                        @if ($dimension['gaps'] === [])
                            {{ __('command_centre.zero_trust.no_gaps') }}
                        @else
                            {{ __('command_centre.zero_trust.dimension_gaps', ['services' => implode(', ', array_slice($dimension['gaps'], 0, 3)).(count($dimension['gaps']) > 3 ? ' +'.(count($dimension['gaps']) - 3) : '')]) }}
                        @endif
                    </p>
                </div>
            @endforeach
        </div>
    </x-grc.card>

    {{-- Data loss prevention --}}
    <x-grc.card
        id="cc-dlp"
        class="scroll-mt-6"
        :title="__('command_centre.sections.dlp')"
        :description="__('command_centre.sections.dlp_description')"
    >
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-white/5">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.blocked') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($dlp['blocked_24h']) }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.last_24h') }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-white/5">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.flagged') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($dlp['flagged_24h']) }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.last_24h') }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-white/5">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.critical_high') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $dlp['critical_high_24h'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($dlp['critical_high_24h']) }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.last_24h') }}</p>
            </div>
            <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-white/5">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.unreviewed') }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $dlp['unreviewed'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400' }}">{{ number_format($dlp['unreviewed']) }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $dlp['last_event_at'] ? __('command_centre.dlp.last_event', ['time' => $dlp['last_event_at']->diffForHumans()]) : __('command_centre.dlp.no_events') }}</p>
            </div>
        </div>

        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.protections') }}</h3>
                <div class="mt-2 flex flex-wrap gap-2">
                    <x-filament::badge color="success">{{ __('command_centre.dlp.native_scanner') }}</x-filament::badge>
                    <x-filament::badge :color="$dlp['upload_scanning_enabled'] ? 'success' : 'warning'">
                        {{ $dlp['upload_scanning_enabled'] ? __('command_centre.dlp.upload_scan_on') : __('command_centre.dlp.upload_scan_off') }}
                    </x-filament::badge>
                    <x-filament::badge :color="$dlp['presidio_configured'] ? 'info' : 'gray'">
                        {{ $dlp['presidio_configured'] ? __('command_centre.dlp.presidio_on') : __('command_centre.dlp.presidio_off') }}
                    </x-filament::badge>
                    <x-filament::badge color="gray">{{ __('command_centre.dlp.identifier_types', ['count' => $dlp['identifier_types']]) }}</x-filament::badge>
                    <x-filament::badge :color="$dlp['active_policies'] === 0 || $dlp['overdue_policies'] > 0 ? 'warning' : 'success'">
                        {{ __('command_centre.dlp.policies', ['count' => $dlp['active_policies'], 'overdue' => $dlp['overdue_policies']]) }}
                    </x-filament::badge>
                </div>
                <p class="mt-3 text-xs leading-5 text-gray-600 dark:text-gray-300">{{ __('command_centre.dlp.protections_help') }}</p>
            </div>

            <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                <div class="flex items-start justify-between gap-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.quality') }}</h3>
                    <span class="text-xs font-semibold tabular-nums {{ $dlp['quality']['targets_missed'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400' }}">
                        {{ __('command_centre.dlp.rate', ['rate' => $dlp['quality']['rate'] === null ? '—' : $dlp['quality']['rate'].'%']) }}
                    </span>
                </div>
                <p class="mt-2 text-xs text-gray-600 dark:text-gray-300">
                    {{ __('command_centre.dlp.quality_summary', [
                        'met' => $dlp['quality']['targets_met'],
                        'missed' => $dlp['quality']['targets_missed'],
                        'insufficient' => $dlp['quality']['insufficient'],
                        'reviewed' => $dlp['quality']['reviewed'],
                    ]) }}
                </p>
                @if ($dlp['quality']['above_target'] !== [])
                    <p class="mt-2 text-[11px] leading-4 text-amber-700 dark:text-amber-400">
                        {{ __('command_centre.dlp.above_target', ['types' => implode(', ', $dlp['quality']['above_target'])]) }}
                    </p>
                @endif
                <div class="mt-3 flex flex-wrap items-center gap-3 text-xs font-semibold">
                    <a href="{{ $dlp['quality_url'] }}" class="text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ __('command_centre.dlp.open_quality') }} &rarr;</a>
                    @if ($dlp['findings_url'])
                        <a href="{{ $dlp['findings_url'] }}" class="text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ __('command_centre.dlp.open_queue') }} &rarr;</a>
                    @endif
                    @if ($dlp['policies_url'])
                        <a href="{{ $dlp['policies_url'] }}" class="text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ __('command_centre.dlp.open_policies') }} &rarr;</a>
                    @endif
                </div>
            </div>
        </div>
        <p class="mt-3 text-[11px] leading-4 text-gray-500 dark:text-gray-400">{{ __('command_centre.dlp.privacy_note') }}</p>
    </x-grc.card>

    {{-- Action queue --}}
    <x-grc.card id="cc-queue" class="scroll-mt-6" :title="__('command_centre.sections.queue')" :description="__('command_centre.sections.queue_description')">
        @if ($queue === [])
            <x-grc.empty-state icon="heroicon-o-check-circle" :title="__('command_centre.queue.empty_title')" :description="__('command_centre.queue.empty_description')" />
        @else
            <ul class="divide-y divide-gray-100 dark:divide-white/5">
                @foreach ($queue as $item)
                    <li class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-filament::badge :color="$severityTone($item['severity'])">{{ __('command_centre.criticality.'.$item['severity']) }}</x-filament::badge>
                                <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $item['title'] }}</p>
                            </div>
                            <p class="mt-1 text-xs leading-5 text-gray-600 dark:text-gray-300">{{ $item['detail'] }}</p>
                        </div>
                        @if ($item['url'])
                            <a href="{{ $item['url'] }}" class="shrink-0 text-xs font-semibold text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ $item['label'] }} &rarr;</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-grc.card>

    {{-- Systems and services --}}
    <x-grc.card id="cc-services" class="scroll-mt-6" :title="__('command_centre.sections.services')" :description="__('command_centre.sections.services_description')">
        @if ($services === [])
            <x-grc.empty-state icon="heroicon-o-server-stack" :title="__('command_centre.sections.services')" :description="__('command_centre.sections.services_description')" />
        @else
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($services as $service)
                @php
                    $console = $service['console'];
                    $traffic = $service['api_target'] ? ($conversations['by_target'][$service['api_target']] ?? null) : null;
                    $trafficUrl = $service['api_target'] ? \App\Filament\Pages\ApiConversations::getUrl(['target' => $service['api_target']]) : null;
                    $probeAllowed = $decision('probe_services')['allowed'];
                    $zt = $zeroTrust['by_service'][$service['key']] ?? ['passed' => 0, 'total' => 7, 'missing' => []];
                @endphp
                <article class="flex flex-col rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-white/[0.03]">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $service['label'] }}</h3>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $service['role'] }}</p>
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-1">
                            <x-filament::badge :color="$statusTone($service['status'], $service['stale'])">
                                {{ $service['stale'] ? __('command_centre.statuses.stale') : __('command_centre.statuses.'.$service['status']) }}
                            </x-filament::badge>
                            <span class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">{{ __('command_centre.criticality.'.$service['criticality']) }}</span>
                        </div>
                    </div>

                    <p class="mt-2 text-xs leading-5 text-gray-600 dark:text-gray-300">{{ $service['description'] }}</p>

                    <dl class="mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-[11px] text-gray-500 dark:text-gray-400">
                        <div>
                            <dt class="sr-only">{{ __('command_centre.service_card.owner') }}</dt>
                            <dd>{{ __('command_centre.service_card.owner', ['owner' => $service['owner_label']]) }}</dd>
                        </div>
                        <div>
                            <dt class="sr-only">{{ __('command_centre.service_card.checked') }}</dt>
                            <dd>{{ $service['checked_at'] ? __('command_centre.service_card.checked', ['time' => $service['checked_at']->diffForHumans()]) : __('command_centre.service_card.never_checked') }}</dd>
                        </div>
                        @if ($service['http_status'] !== null || $service['latency_ms'] !== null)
                            <div class="col-span-2">
                                <dd class="font-mono text-[11px] text-gray-600 dark:text-gray-300">
                                    HTTP {{ $service['http_status'] ?? '—' }} · {{ $service['latency_ms'] !== null ? number_format($service['latency_ms']).' ms' : '—' }}
                                </dd>
                            </div>
                        @endif
                        @if ($service['error_message'])
                            <div class="col-span-2">
                                <dd class="break-words text-rose-600 dark:text-rose-400">{{ $service['error_message'] }}</dd>
                            </div>
                        @endif
                        <div class="col-span-2">
                            <dd>
                                @if ($traffic)
                                    {{ __('command_centre.service_card.api', ['calls' => number_format($traffic['calls']), 'failures' => number_format($traffic['failures'])]) }}
                                @else
                                    {{ __('command_centre.service_card.no_traffic') }}
                                @endif
                            </dd>
                        </div>
                        <div class="col-span-2">
                            <dd>
                                <span @class([
                                    'font-medium',
                                    'text-emerald-600 dark:text-emerald-400' => $zt['missing'] === [],
                                    'text-amber-600 dark:text-amber-400' => $zt['missing'] !== [],
                                ]) @if ($zt['missing'] !== []) title="{{ __('command_centre.zero_trust.tile_missing', ['checks' => implode(', ', $zt['missing'])]) }}" @endif>
                                    {{ __('command_centre.zero_trust.tile', ['passed' => $zt['passed'], 'total' => $zt['total']]) }}
                                </span>
                            </dd>
                        </div>
                    </dl>

                    <div class="mt-auto flex flex-wrap items-center gap-2 pt-4">
                        @if ($probeAllowed)
                            <button type="button" wire:click="probeService('{{ $service['key'] }}')" wire:loading.attr="disabled" class="rounded-lg bg-white px-2.5 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-inset ring-gray-200 hover:bg-gray-50 disabled:opacity-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10">
                                {{ __('command_centre.service_card.probe') }}
                            </button>
                        @else
                            <button type="button" disabled title="{{ $decision('probe_services')['reason_label'] }}" class="inline-flex cursor-not-allowed items-center gap-1 rounded-lg bg-gray-100 px-2.5 py-1.5 text-xs font-semibold text-gray-400 dark:bg-white/5 dark:text-gray-500">
                                <x-filament::icon icon="heroicon-o-lock-closed" class="h-3 w-3" aria-hidden="true" />
                                {{ __('command_centre.service_card.probe') }}
                            </button>
                        @endif

                        @if ($console['allowed'] && $service['admin_url'])
                            <a href="{{ $service['admin_url'] }}" target="_blank" rel="noopener noreferrer" class="rounded-lg bg-gray-900 px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-gray-800 dark:bg-white dark:text-gray-900 dark:hover:bg-gray-100">
                                {{ __('command_centre.service_card.console') }}
                            </a>
                        @else
                            <span class="inline-flex items-center gap-1 rounded-lg bg-gray-100 px-2.5 py-1.5 text-xs font-semibold text-gray-500 dark:bg-white/5 dark:text-gray-400" title="{{ $console['reason_label'] }}" aria-label="{{ __('command_centre.service_card.console_locked') }}: {{ $console['reason_label'] }}">
                                <x-filament::icon icon="heroicon-o-lock-closed" class="h-3 w-3" aria-hidden="true" />
                                {{ __('command_centre.service_card.console_locked') }}
                            </span>
                        @endif

                        @if ($trafficUrl)
                            <a href="{{ $trafficUrl }}" class="ml-auto text-xs font-semibold text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                {{ __('command_centre.service_card.traffic') }} &rarr;
                            </a>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
        @endif
    </x-grc.card>

    {{-- OpenMetadata consolidation --}}
    <x-grc.card
        id="cc-catalog"
        class="scroll-mt-6"
        :title="__('command_centre.sections.catalog')"
        :description="__('command_centre.sections.catalog_description')"
        :href="$catalog['openmetadata_url'] ?? $links['data_posture']"
        :link-label="__('command_centre.catalog.open')"
    >
        @if (! ($catalog['configured'] ?? false))
            <x-grc.empty-state
                icon="heroicon-o-circle-stack"
                :title="__('command_centre.catalog.not_connected')"
                :description="__('command_centre.catalog.not_connected_detail')"
                :action-label="__('command_centre.catalog.posture')"
                :action-url="$links['data_posture']"
            />
        @else
            <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                <span>{{ __('command_centre.catalog.consolidated_from', ['services' => $catalog['inventory']['database_services'], 'databases' => $catalog['inventory']['databases']]) }}</span>
                @if ($catalog['last_collected'])
                    <span aria-hidden="true">·</span>
                    <span>{{ __('command_centre.catalog.last_collected', ['time' => $catalog['last_collected']->diffForHumans()]) }}</span>
                @endif
                @if ($catalog['stale'])
                    <x-filament::badge color="warning">{{ __('command_centre.catalog.stale') }}</x-filament::badge>
                @endif
                <span>
                    @if (($catalog['inventory']['test_cases'] ?? 0) > 0)
                        {{ __('command_centre.catalog.data_quality', [
                            'tests' => number_format($catalog['inventory']['test_cases']),
                            'failed' => number_format($catalog['inventory']['quality_failed'] ?? 0),
                            'rate' => $catalog['inventory']['quality_pass_rate'] ?? '—',
                        ]) }}
                    @else
                        {{ __('command_centre.catalog.data_quality_unknown') }}
                    @endif
                </span>
            </div>

            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
                @foreach ([
                    ['key' => 'database_services', 'label' => __('command_centre.catalog.database_services')],
                    ['key' => 'databases', 'label' => __('command_centre.catalog.databases')],
                    ['key' => 'schemas', 'label' => __('command_centre.catalog.schemas')],
                    ['key' => 'tables', 'label' => __('command_centre.catalog.tables')],
                    ['key' => 'columns', 'label' => __('command_centre.catalog.columns')],
                    ['key' => 'ml_models', 'label' => __('command_centre.catalog.ml_models')],
                ] as $metric)
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ $metric['label'] }}</p>
                        <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format((int) ($catalog['inventory'][$metric['key']] ?? 0)) }}</p>
                    </div>
                @endforeach
            </div>

            <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                    <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ __('command_centre.catalog.owned') }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $catalog['summary']['owned'] }} / {{ $catalog['summary']['tables'] }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                    <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ __('command_centre.catalog.classified') }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $catalog['summary']['classified'] }} / {{ $catalog['summary']['tables'] }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                    <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ __('command_centre.catalog.pipelines') }} / {{ __('command_centre.catalog.dashboards') }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $catalog['inventory']['pipelines'] }} / {{ $catalog['inventory']['dashboards'] }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                    <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ __('command_centre.catalog.topics') }} / {{ __('command_centre.catalog.domains') }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $catalog['inventory']['topics'] }} / {{ $catalog['inventory']['domains'] }}</p>
                </div>
            </div>

            @if (($sqlCompliance['summary']['databases'] ?? 0) > 0)
                <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2.5 dark:border-white/10 dark:bg-white/5">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold text-gray-900 dark:text-white">{{ __('command_centre.catalog.sql_heading') }}</p>
                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                            {{ __('command_centre.catalog.sql_detail', [
                                'databases' => $sqlCompliance['summary']['databases'] ?? 0,
                                'pending' => $sqlCompliance['summary']['pending'] ?? 0,
                                'accepted' => $sqlCompliance['summary']['accepted'] ?? 0,
                                'sensitive' => $sqlCompliance['summary']['sensitive'] ?? 0,
                                'tables' => $sqlCompliance['summary']['tables'] ?? 0,
                            ]) }}
                        </p>
                    </div>
                    @if ($sqlCompliance['url'])
                        <a href="{{ $sqlCompliance['url'] }}" class="shrink-0 text-xs font-semibold text-primary-600 hover:text-primary-500 dark:text-primary-400">
                            {{ __('command_centre.catalog.sql_open') }} &rarr;
                        </a>
                    @endif
                </div>
            @endif

            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                <div>
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('command_centre.catalog.top_tags') }}</h3>
                    @if ($catalog['top_tags'] === [])
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('command_centre.catalog.no_tags') }}</p>
                    @else
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($catalog['top_tags'] as $tag => $count)
                                <span class="rounded-lg bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-200">{{ $tag }} <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $count }}</span></span>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div>
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('command_centre.catalog.mapped') }}</h3>
                    @if ($catalog['mapped_classifications'] === [])
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">—</p>
                    @else
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($catalog['mapped_classifications'] as $code => $count)
                                <span class="rounded-lg bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-200">{{ $code }} <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $count }}</span></span>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>

            @if ($catalog['services'] !== [])
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm" aria-label="{{ __('command_centre.sections.catalog') }}">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-3">{{ __('command_centre.catalog.source') }}</th>
                                <th class="py-2 pr-3">{{ __('command_centre.catalog.type') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('command_centre.catalog.tables_short') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('command_centre.catalog.cols') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('command_centre.catalog.coverage') }}</th>
                                <th class="py-2">{{ __('command_centre.catalog.status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($catalog['services'] as $row)
                                <tr>
                                    <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $row['type'] }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($row['tables']) }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ number_format($row['columns']) }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">
                                        {{ $row['owner_percent'] ?? 0 }}% / {{ $row['classified_percent'] ?? 0 }}%
                                    </td>
                                    <td class="py-2.5">
                                        <x-filament::badge :color="$row['status_color']">{{ $row['status'] }}</x-filament::badge>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </x-grc.card>

    {{-- API conversations --}}
    <x-grc.card
        id="cc-conversations"
        class="scroll-mt-6"
        :title="__('command_centre.sections.conversations')"
        :description="__('command_centre.sections.conversations_description')"
        :href="$links['api_conversations']"
        :link-label="__('command_centre.conversations.open')"
    >
        @if ($conversations['recent_failures'] === [] && $conversations['total'] === 0)
            <x-grc.empty-state icon="heroicon-o-arrows-right-left" :title="__('command_centre.conversations.no_activity')" :description="__('command_centre.conversations.metadata_note')" />
        @elseif ($conversations['recent_failures'] === [])
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('command_centre.conversations.no_failures') }}</p>
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.conversations.metadata_note') }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm" aria-label="{{ __('command_centre.sections.conversations') }}">
                    <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pr-3">{{ __('command_centre.conversations.when') }}</th>
                            <th class="py-2 pr-3">{{ __('command_centre.conversations.target') }}</th>
                            <th class="py-2 pr-3">{{ __('command_centre.conversations.request') }}</th>
                            <th class="py-2 pr-3">{{ __('command_centre.conversations.status') }}</th>
                            <th class="py-2">{{ __('command_centre.conversations.error') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($conversations['recent_failures'] as $failure)
                            <tr>
                                <td class="py-2.5 pr-3 whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">{{ $failure['occurred_at']?->diffForHumans() }}</td>
                                <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $failure['target_app'] ?? '—' }}</td>
                                <td class="py-2.5 pr-3 font-mono text-xs text-gray-600 dark:text-gray-300">{{ $failure['method'] }} {{ $failure['path'] }}</td>
                                <td class="py-2.5 pr-3 text-rose-600 dark:text-rose-400">{{ $failure['status_code'] ?? '—' }}</td>
                                <td class="py-2.5 text-xs text-gray-500 dark:text-gray-400">{{ $failure['error_class'] ?? $failure['error_message'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('command_centre.conversations.metadata_note') }}</p>
        @endif
    </x-grc.card>

    {{-- Access policy and separation of duties --}}
    <x-grc.card id="cc-policy" class="scroll-mt-6" :title="__('command_centre.sections.policy')" :description="__('command_centre.sections.policy_description')">
        <div class="grid gap-3 md:grid-cols-3">
            <div class="rounded-xl bg-gray-50 p-3 text-xs leading-5 text-gray-600 dark:bg-white/5 dark:text-gray-300">{{ __('command_centre.policy.rbac_help') }}</div>
            <div class="rounded-xl bg-gray-50 p-3 text-xs leading-5 text-gray-600 dark:bg-white/5 dark:text-gray-300">{{ __('command_centre.policy.abac_help') }}</div>
            <div class="rounded-xl bg-gray-50 p-3 text-xs leading-5 text-gray-600 dark:bg-white/5 dark:text-gray-300">{{ __('command_centre.policy.pbac_help') }} {{ __('command_centre.policy.sod_help') }}</div>
        </div>

        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('command_centre.policy.capabilities') }}</h3>
                <div class="mt-2 overflow-x-auto">
                    <table class="w-full text-left text-xs" aria-label="{{ __('command_centre.policy.capabilities') }}">
                        <thead class="text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-1.5 pr-3">{{ __('command_centre.policy.capability') }}</th>
                                <th class="py-1.5 pr-3">{{ __('command_centre.policy.decision') }}</th>
                                <th class="py-1.5">{{ __('command_centre.policy.reason') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($policy['decisions'] as $capability => $capDecision)
                                <tr>
                                    <td class="py-1.5 pr-3 font-medium text-gray-800 dark:text-gray-200">{{ __('command_centre.actions.'.$capability) }}</td>
                                    <td class="py-1.5 pr-3">
                                        <x-filament::badge :color="$capDecision['allowed'] ? 'success' : 'gray'">
                                            {{ $capDecision['allowed'] ? __('command_centre.policy.allowed') : __('command_centre.policy.locked') }}
                                        </x-filament::badge>
                                    </td>
                                    <td class="py-1.5 text-gray-500 dark:text-gray-400">{{ $capDecision['reason_label'] }} <span class="text-gray-400">({{ $capDecision['rule_label'] }})</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('command_centre.policy.service_matrix') }}</h3>
                <details class="mt-2 rounded-xl border border-gray-200 dark:border-white/10">
                    <summary class="cursor-pointer px-3 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5">
                        {{ __('command_centre.policy.service_matrix') }} ({{ count($services) }})
                    </summary>
                    <div class="max-h-72 overflow-auto border-t border-gray-200 dark:border-white/10">
                    <table class="w-full text-left text-xs" aria-label="{{ __('command_centre.policy.service_matrix') }}">
                        <thead class="sticky top-0 bg-gray-50 text-gray-500 dark:bg-gray-900 dark:text-gray-400">
                            <tr>
                                <th class="px-2 py-1.5">{{ __('command_centre.policy.service') }}</th>
                                <th class="px-2 py-1.5">{{ __('command_centre.policy.console') }}</th>
                                <th class="px-2 py-1.5">{{ __('command_centre.policy.maintenance') }}</th>
                                <th class="px-2 py-1.5">{{ __('command_centre.policy.destructive') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($services as $service)
                                @php
                                    $matrix = $policy['service_decisions'][$service['key']] ?? [];
                                @endphp
                                <tr>
                                    <td class="px-2 py-1.5 font-medium text-gray-800 dark:text-gray-200">{{ $service['label'] }}</td>
                                    @foreach (['console', 'maintenance', 'destructive'] as $column)
                                        @php
                                            $cell = $matrix[$column] ?? ['allowed' => false, 'reason_label' => ''];
                                        @endphp
                                        <td class="px-2 py-1.5">
                                            <span title="{{ $cell['reason_label'] }}" @class([
                                                'inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[10px] font-semibold',
                                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300' => $cell['allowed'],
                                                'bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-400' => ! $cell['allowed'],
                                            ])>
                                                @if ($cell['allowed'])
                                                    {{ __('command_centre.policy.allowed') }}
                                                @else
                                                    <x-filament::icon icon="heroicon-o-lock-closed" class="h-3 w-3" aria-hidden="true" />
                                                    {{ __('command_centre.policy.locked') }}
                                                @endif
                                            </span>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                </details>
                <p class="mt-2 text-[11px] leading-4 text-gray-500 dark:text-gray-400">{{ __('command_centre.policy.sod_help') }}</p>
            </div>
        </div>

        @if ($policy['mfa'] === false)
            <p class="mt-3 text-xs text-amber-700 dark:text-amber-400">
                {{ __('command_centre.policy.mfa_missing') }}
                <a href="{{ route('filament.app.pages.me') }}" class="font-semibold underline">{{ __('command_centre.policy.mfa_enrol_link') }}</a>
            </p>
        @endif

        @if ($cc['recent_actions'] !== [])
            <div class="mt-4">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('command_centre.policy.recent_actions') }}</h3>
                <div class="mt-2 overflow-x-auto">
                    <table class="w-full text-left text-xs" aria-label="{{ __('command_centre.policy.recent_actions') }}">
                        <thead class="text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-1.5 pr-3">{{ __('command_centre.policy.when') }}</th>
                                <th class="py-1.5 pr-3">{{ __('command_centre.policy.action') }}</th>
                                <th class="py-1.5 pr-3">{{ __('command_centre.policy.service') }}</th>
                                <th class="py-1.5 pr-3">{{ __('command_centre.policy.outcome') }}</th>
                                <th class="py-1.5">{{ __('command_centre.policy.detail') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($cc['recent_actions'] as $recent)
                                <tr>
                                    <td class="py-1.5 pr-3 whitespace-nowrap text-gray-500 dark:text-gray-400">{{ $recent['created_at']?->diffForHumans() }}</td>
                                    <td class="py-1.5 pr-3 font-medium text-gray-800 dark:text-gray-200">{{ $recent['action_label'] }}</td>
                                    <td class="py-1.5 pr-3 text-gray-600 dark:text-gray-300">{{ $recent['service_key'] ?? '—' }}</td>
                                    <td class="py-1.5 pr-3">
                                        <x-filament::badge :color="match ($recent['outcome']) { 'succeeded' => 'success', 'denied' => 'warning', default => 'danger' }">
                                            {{ __('command_centre.policy.outcomes.'.$recent['outcome']) }}
                                        </x-filament::badge>
                                    </td>
                                    <td class="py-1.5 text-gray-500 dark:text-gray-400">{{ $recent['detail'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </x-grc.card>
</section>
