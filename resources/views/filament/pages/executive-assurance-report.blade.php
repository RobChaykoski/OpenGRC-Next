<x-filament-panels::page>
    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.assurance')"
            :title="__('executive_assurance.title')"
            :description="__('executive_assurance.description')"
            icon="heroicon-o-presentation-chart-line"
        >
            <button type="button" wire:click="downloadPdf" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('executive_assurance.actions.download_pdf') }}
            </button>
            <a href="{{ $links['governance'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('executive_assurance.actions.governance') }}
            </a>
            <a href="{{ $links['matrix'] }}" class="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-slate-200 hover:bg-white/10 hover:text-white">
                {{ __('executive_assurance.actions.matrix') }}
            </a>
        </x-grc.page-hero>

        <div class="flex flex-wrap items-center gap-3 text-xs text-gray-500 dark:text-gray-400">
            <span>{{ __('executive_assurance.generated', ['time' => $report['generated_at']->toDayDateTimeString()]) }}</span>
            <span aria-hidden="true">·</span>
            @if ($report['governance']['catalog']['last_collected'] ?? null)
                <span>{{ __('executive_assurance.snapshot', ['time' => $report['governance']['catalog']['last_collected']->toDayDateTimeString()]) }}</span>
            @else
                <span>{{ __('executive_assurance.no_catalog') }}</span>
            @endif
        </div>

        @php
            $assurance = $report['assurance'] ?? null;
            $controls = $report['controls'] ?? [];
            $zt = $report['zero_trust'] ?? [];
            $dlp = $report['dlp'] ?? [];
            $gov = $report['governance'] ?? [];
            $govCatalog = $gov['catalog'] ?? [];
            $govSql = $gov['sql']['summary'] ?? [];
            $govAssets = $gov['assets'] ?? [];
            $governanceScore = $govCatalog['classified_percent'] ?? null;
        @endphp

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <x-grc.stat-card
                :label="__('executive_assurance.stats.assurance')"
                :value="$assurance ? $assurance['score'].'%' : '—'"
                :detail="$assurance
                    ? __('executive_assurance.stats.assurance_detail', [
                        'framework' => $assurance['framework'] ?? '',
                        'reviewed' => $assurance['counts']['reviewed'] ?? 0,
                        'outcomes' => $assurance['outcomes'] ?? 0,
                    ])
                    : __('executive_assurance.stats.assurance_none')"
                :tone="$assurance ? (($assurance['score'] ?? 0) >= 80 ? 'success' : 'warning') : 'neutral'"
                icon="heroicon-o-shield-check"
            />
            <x-grc.stat-card
                :label="__('executive_assurance.stats.controls')"
                :value="($controls['total'] ?? 0) > 0 ? (($controls['effective'] ?? 0) / max(1, $controls['total']) * 100).'%' : '—'"
                :detail="__('executive_assurance.stats.controls_detail', [
                    'effective' => $controls['effective'] ?? 0,
                    'partial' => $controls['partial'] ?? 0,
                    'ineffective' => $controls['ineffective'] ?? 0,
                    'unknown' => $controls['unknown'] ?? 0,
                ])"
                :tone="($controls['ineffective'] ?? 0) > 0 ? 'danger' : (($controls['partial'] ?? 0) > 0 ? 'warning' : 'success')"
                icon="heroicon-o-clipboard-document-check"
            />
            <x-grc.stat-card
                :label="__('executive_assurance.stats.findings')"
                :value="number_format($report['open_findings'] ?? 0)"
                :detail="__('executive_assurance.stats.findings_detail', [
                    'overdue' => $report['overdue_findings'] ?? 0,
                    'failed' => $report['failed_checks'] ?? 0,
                ])"
                :tone="($report['overdue_findings'] ?? 0) > 0 ? 'danger' : (($report['open_findings'] ?? 0) > 0 ? 'warning' : 'success')"
                icon="heroicon-o-exclamation-triangle"
            />
            <x-grc.stat-card
                :label="__('executive_assurance.stats.zero_trust')"
                :value="array_key_exists('score', $zt) && $zt['score'] !== null ? $zt['score'].'%' : '—'"
                :detail="__('executive_assurance.stats.zero_trust_detail', [
                    'covered' => $zt['fully_covered'] ?? 0,
                    'total' => $zt['services_total'] ?? 0,
                ])"
                :tone="($zt['services_with_gaps'] ?? 0) === 0 ? 'success' : 'warning'"
                icon="heroicon-o-lock-closed"
            />
            <x-grc.stat-card
                :label="__('executive_assurance.stats.dlp')"
                :value="number_format($dlp['events_24h'] ?? 0)"
                :detail="__('executive_assurance.stats.dlp_detail', [
                    'blocked' => $dlp['blocked_24h'] ?? 0,
                    'flagged' => $dlp['flagged_24h'] ?? 0,
                    'unreviewed' => $dlp['unreviewed'] ?? 0,
                ])"
                :tone="($dlp['critical_high_24h'] ?? 0) > 0 ? 'danger' : (($dlp['events_24h'] ?? 0) > 0 ? 'warning' : 'success')"
                icon="heroicon-o-shield-exclamation"
            />
        </div>

        <div class="grid gap-6 xl:grid-cols-2">
            <x-grc.card :title="__('executive_assurance.sections.assurance')" :description="__('executive_assurance.sections.assurance_description')">
                <dl class="grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                    @foreach ([
                        ['label' => __('executive_assurance.controls.effective'), 'value' => $controls['effective'] ?? 0, 'tone' => 'success'],
                        ['label' => __('executive_assurance.controls.partial'), 'value' => $controls['partial'] ?? 0, 'tone' => 'warning'],
                        ['label' => __('executive_assurance.controls.ineffective'), 'value' => $controls['ineffective'] ?? 0, 'tone' => 'danger'],
                        ['label' => __('executive_assurance.controls.unknown'), 'value' => $controls['unknown'] ?? 0, 'tone' => 'neutral'],
                    ] as $metric)
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ $metric['label'] }}</dt>
                            <dd class="mt-1 text-lg font-semibold tabular-nums {{ $metric['tone'] === 'danger' ? 'text-rose-600 dark:text-rose-400' : ($metric['tone'] === 'warning' ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white') }}">{{ number_format($metric['value']) }}</dd>
                        </div>
                    @endforeach
                </dl>
                <dl class="mt-4 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.controls.implementations') }}</dt>
                        <dd class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ number_format($report['stats']['implementations'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.controls.audits_in_progress') }}</dt>
                        <dd class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ number_format($report['stats']['audits_in_progress'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.controls.audits_completed') }}</dt>
                        <dd class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ number_format($report['stats']['audits_completed'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.controls.failed_checks') }}</dt>
                        <dd class="mt-1 text-lg font-semibold {{ ($report['failed_checks'] ?? 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($report['failed_checks'] ?? 0) }}</dd>
                    </div>
                </dl>
                @if ($assurance && is_array($assurance['components'] ?? null))
                    <h3 class="mt-5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('executive_assurance.controls.assurance_components') }}</h3>
                    <div class="mt-2 overflow-x-auto">
                        <table class="w-full text-left text-xs" aria-label="{{ __('executive_assurance.controls.assurance_components') }}">
                            <thead class="text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-1.5 pr-3">{{ __('executive_assurance.controls.component') }}</th>
                                    <th class="py-1.5 pr-3 text-right">{{ __('executive_assurance.controls.weight') }}</th>
                                    <th class="py-1.5 pr-3 text-right">{{ __('executive_assurance.controls.value') }}</th>
                                    <th class="py-1.5 text-right">{{ __('executive_assurance.controls.weighted') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($assurance['components'] as $key => $component)
                                    <tr>
                                        <td class="py-1.5 pr-3 text-gray-700 dark:text-gray-200">{{ __('assurance.score.components.'.$key) }}</td>
                                        <td class="py-1.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $component['weight'] }}%</td>
                                        <td class="py-1.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $component['value'] }}%</td>
                                        <td class="py-1.5 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $component['weighted'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-grc.card>

            <x-grc.card :title="__('executive_assurance.sections.risks')" :description="__('executive_assurance.sections.risks_description')" :href="$links['risks']" :link-label="__('executive_assurance.actions.risks')">
                <dl class="grid grid-cols-3 gap-3 text-xs">
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.risks.active') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($report['risks']['active'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.risks.high_residual') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums {{ ($report['risks']['high_residual'] ?? 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($report['risks']['high_residual'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.risks.expired_acceptances') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums {{ ($report['risks']['expired_acceptances'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($report['risks']['expired_acceptances'] ?? 0) }}</dd>
                    </div>
                </dl>
                @if (($report['risks']['top'] ?? collect())->isEmpty())
                    <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">{{ __('executive_assurance.risks.empty') }}</p>
                @else
                    <h3 class="mt-4 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('executive_assurance.risks.top') }}</h3>
                    <div class="mt-2 overflow-x-auto">
                        <table class="w-full text-left text-xs" aria-label="{{ __('executive_assurance.risks.top') }}">
                            <thead class="text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-1.5 pr-3">{{ __('executive_assurance.risks.name') }}</th>
                                    <th class="py-1.5 pr-3 text-right">{{ __('executive_assurance.risks.residual') }}</th>
                                    <th class="py-1.5">{{ __('executive_assurance.risks.status') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($report['risks']['top'] as $risk)
                                    <tr>
                                        <td class="py-1.5 pr-3 text-gray-700 dark:text-gray-200">{{ $risk->name }}</td>
                                        <td class="py-1.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $risk->residual_risk ?? '—' }}</td>
                                        <td class="py-1.5 text-gray-600 dark:text-gray-300">{{ $risk->status?->getLabel() ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-grc.card>
        </div>

        <div class="grid gap-6 xl:grid-cols-2">
            <x-grc.card :title="__('executive_assurance.sections.zero_trust')" :description="__('executive_assurance.sections.zero_trust_description')">
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <x-filament::badge :color="($zt['services_with_gaps'] ?? 0) === 0 ? 'success' : 'warning'">
                        {{ $zt['score'] ?? '—' }}%
                    </x-filament::badge>
                    <span class="text-gray-600 dark:text-gray-300">
                        {{ __('executive_assurance.zero_trust.covered', ['covered' => $zt['fully_covered'] ?? 0, 'total' => $zt['services_total'] ?? 0]) }}
                    </span>
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('executive_assurance.zero_trust.checks', ['passed' => $zt['passed'] ?? 0, 'total' => $zt['total'] ?? 0]) }}</span>
                </div>
                @if (is_array($zt['dimensions'] ?? null) && $zt['dimensions'] !== [])
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-xs" aria-label="{{ __('executive_assurance.zero_trust.dimensions') }}">
                            <thead class="text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-1.5 pr-3">{{ __('executive_assurance.zero_trust.dimension') }}</th>
                                    <th class="py-1.5 pr-3 text-right">{{ __('executive_assurance.zero_trust.passed') }}</th>
                                    <th class="py-1.5 text-right">{{ __('executive_assurance.zero_trust.total') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($zt['dimensions'] as $dimension)
                                    <tr>
                                        <td class="py-1.5 pr-3 text-gray-700 dark:text-gray-200">{{ $dimension['label'] ?? $dimension['key'] }}</td>
                                        <td class="py-1.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $dimension['passed'] ?? 0 }}</td>
                                        <td class="py-1.5 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $dimension['total'] ?? 0 }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <div class="mt-4 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <p class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.dlp.blocked') }}</p>
                        <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $dlp['blocked_24h'] ?? 0 }}</p>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <p class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.dlp.flagged') }}</p>
                        <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $dlp['flagged_24h'] ?? 0 }}</p>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <p class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.dlp.unreviewed') }}</p>
                        <p class="mt-1 text-lg font-semibold tabular-nums {{ ($dlp['unreviewed'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">{{ $dlp['unreviewed'] ?? 0 }}</p>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <p class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.dlp.quality_rate') }}</p>
                        <p class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $dlp['quality']['rate'] ?? '—' }}</p>
                    </div>
                </div>
                <p class="mt-3 text-[11px] text-gray-500 dark:text-gray-400">{{ __('executive_assurance.dlp.privacy') }}</p>
            </x-grc.card>

            <x-grc.card :title="__('executive_assurance.sections.governance')" :description="__('executive_assurance.sections.governance_description')" :href="$links['governance']" :link-label="__('executive_assurance.actions.governance')">
                <dl class="grid grid-cols-2 gap-3 text-xs sm:grid-cols-3">
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.catalog_tables') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($govCatalog['tables'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.catalog_classified') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $govCatalog['classified_percent'] ?? '—' }}%</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.catalog_sensitive') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($govCatalog['sensitive'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.data_quality') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums {{ ($govCatalog['quality_failed'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">
                            {{ ($govCatalog['quality_pass_rate'] ?? null) !== null ? $govCatalog['quality_pass_rate'].'%' : '—' }}
                        </dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.sql_pending') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums {{ ($govSql['pending'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($govSql['pending'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.sql_accepted') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($govSql['accepted'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.assets_total') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($govAssets['total'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.assets_unowned') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums {{ ($govAssets['unowned'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($govAssets['unowned'] ?? 0) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.governance.assets_unclassified') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums {{ ($govAssets['unclassified'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-950 dark:text-white' }}">{{ number_format($govAssets['unclassified'] ?? 0) }}</dd>
                    </div>
                </dl>
            </x-grc.card>
        </div>

        @if (($report['detection']['report'] ?? null) !== null)
            @php
                $detectionReport = $report['detection']['report'];
                $detectionMetrics = $detectionReport['detection'];
                $detectionInvestigation = $detectionReport['investigation'];
                $detectionResponse = $detectionReport['response'];
                $detectionBdi = $detectionReport['behavioural_detection_integrity'];
                $detectionPercent = fn (?float $value): string => $value === null
                    ? __('detection.unknown')
                    : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
            @endphp
            <x-grc.card
                :title="__('executive_assurance.sections.detection')"
                :description="__('executive_assurance.sections.detection_description')"
                :href="\App\Filament\Pages\DetectionEfficacy::getUrl()"
                :link-label="__('detection.dashboard.open')"
            >
                <dl class="grid grid-cols-2 gap-3 text-xs sm:grid-cols-5">
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.coverage') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $detectionPercent($detectionMetrics['validated_behavioural_detection_coverage_percent']) }}</dd>
                        <dd class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.coverage_detail', ['detected' => $detectionMetrics['detected'], 'finalised' => $detectionMetrics['finalised_tests']]) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.missed') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $detectionPercent($detectionMetrics['missed_detection_rate_percent']) }}</dd>
                        <dd class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.missed_detail', ['missed' => $detectionMetrics['missed'], 'partial' => $detectionMetrics['partial']]) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.context') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $detectionPercent($detectionInvestigation['context_completeness_percent']) }}</dd>
                        <dd class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.context_detail', ['complete' => $detectionInvestigation['context_complete'], 'assessed' => $detectionInvestigation['context_assessed']]) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.response') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $detectionPercent($detectionResponse['response_effectiveness_rate_percent']) }}</dd>
                        <dd class="text-gray-500 dark:text-gray-400">{{ $detectionResponse['containment_attempts'] > 0 ? __('detection.stats.response_detail', ['effective' => $detectionResponse['effective_verified'], 'attempts' => $detectionResponse['containment_attempts']]) : __('detection.stats.no_attempts') }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.stats.bdi') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ $detectionPercent($detectionBdi['composite_percent']) }}</dd>
                        <dd class="text-gray-500 dark:text-gray-400">{{ __('detection.scope.tested_only') }}</dd>
                    </div>
                </dl>
            </x-grc.card>
        @endif

        @php
            $beyond = $report['beyond_baseline'] ?? null;
            $beyondEntries = is_array($beyond['entries'] ?? null) ? array_slice($beyond['entries'], 0, 5) : [];
        @endphp
        <x-grc.card
            :title="__('executive_assurance.sections.beyond_baseline')"
            :description="__('executive_assurance.sections.beyond_baseline_description').($beyond ? ' '.__('executive_assurance.beyond_baseline.framework', ['framework' => $beyond['framework']]) : '')"
            :href="$beyond ? \App\Filament\Pages\BeyondBaseline::getUrl(['framework' => $beyond['framework']]) : \App\Filament\Pages\BeyondBaseline::getUrl()"
            :link-label="__('executive_assurance.beyond_baseline.open')"
        >
            @if (! $beyond || ($beyond['counts']['beyond_baseline'] ?? 0) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('executive_assurance.beyond_baseline.empty') }}</p>
            @else
                <p class="text-sm text-gray-700 dark:text-gray-200">
                    {{ __('executive_assurance.beyond_baseline.summary', ['count' => $beyond['counts']['beyond_baseline'], 'outcomes' => $beyond['outcomes'], 'percent' => $beyond['coverage_percent']]) }}
                </p>
                <dl class="mt-4 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('assurance.score.components.automation') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($beyond['counts']['automated']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.beyond_baseline.validated') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($beyond['counts']['validated']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.beyond_baseline.multi_source') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($beyond['counts']['multi_source']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('executive_assurance.beyond_baseline.tested') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($beyond['counts']['tested']) }}</dd>
                    </div>
                </dl>
                @if ($beyondEntries !== [])
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-xs" aria-label="{{ __('executive_assurance.beyond_baseline.top') }}">
                            <thead class="text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-1.5 pr-3">{{ __('executive_assurance.beyond_baseline.code') }}</th>
                                    <th class="py-1.5 pr-3">{{ __('executive_assurance.beyond_baseline.name') }}</th>
                                    <th class="py-1.5">{{ __('executive_assurance.beyond_baseline.signals') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($beyondEntries as $entry)
                                    <tr>
                                        <td class="py-1.5 pr-3 font-mono text-[11px] text-primary-600 dark:text-primary-400">{{ $entry['code'] }}</td>
                                        <td class="py-1.5 pr-3 text-gray-700 dark:text-gray-200">{{ $entry['name'] }}</td>
                                        <td class="py-1.5 text-gray-600 dark:text-gray-300">
                                            {{ collect($entry['signals'])->map(fn (string $signal): string => __('beyond_baseline.signals.'.$signal))->join(' · ') }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </x-grc.card>

        <x-grc.card :title="__('executive_assurance.sections.findings')" :description="__('executive_assurance.sections.findings_description')" :href="$links['findings']" :link-label="__('executive_assurance.actions.findings')">
            @if (($report['recent_findings'] ?? []) === [])
                <p class="text-sm text-emerald-600 dark:text-emerald-400">{{ __('executive_assurance.findings.empty') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm" aria-label="{{ __('executive_assurance.sections.findings') }}">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-3">{{ __('executive_assurance.findings.title') }}</th>
                                <th class="py-2 pr-3">{{ __('executive_assurance.findings.severity') }}</th>
                                <th class="py-2 pr-3">{{ __('executive_assurance.findings.due') }}</th>
                                <th class="py-2">{{ __('executive_assurance.findings.owner') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($report['recent_findings'] as $finding)
                                <tr>
                                    <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $finding->title }}</td>
                                    <td class="py-2.5 pr-3">
                                        <x-filament::badge :color="$finding->severity?->getColor() ?? 'gray'">{{ $finding->severity?->getLabel() ?? '—' }}</x-filament::badge>
                                    </td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $finding->due_at?->toDateString() ?? '—' }}</td>
                                    <td class="py-2.5 text-gray-600 dark:text-gray-300">{{ $finding->owner?->name ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-grc.card>
    </div>
</x-filament-panels::page>
