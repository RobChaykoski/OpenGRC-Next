<x-filament-panels::page>
    @php
        $detection = $report['detection'];
        $investigation = $report['investigation'];
        $response = $report['response'];
        $bdi = $report['behavioural_detection_integrity'];
        $scope = $report['scope'];
        $latest = filled($scope['latest_collected_at'] ?? null)
            ? \Carbon\CarbonImmutable::parse((string) $scope['latest_collected_at'])
            : null;
        $missingComponents = collect($bdi['missing_components'] ?? [])
            ->map(fn (string $key): string => __('detection.bdi.'.$key))
            ->join(', ');

        $fmtPercent = fn (?float $value): string => $value === null
            ? __('detection.unknown')
            : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
        $fmtRatio = fn (int $numerator, int $denominator, ?float $percent): string => $percent === null
            ? __('detection.unknown')
            : $fmtPercent($percent).' ('.$numerator.'/'.$denominator.')';
        $fmtInt = fn (?int $value): string => $value === null ? __('detection.unknown') : number_format($value);
        $boolLabel = fn (?bool $value): string => $value === null
            ? __('detection.unknown')
            : ($value ? __('detection.yes') : __('detection.no'));
        $boolMeasured = fn (?bool $value): string => $value === null
            ? __('detection.not_measured')
            : ($value ? __('detection.yes') : __('detection.no'));
        $tone = fn (?float $value): string => $value === null
            ? 'neutral'
            : ($value >= 80 ? 'success' : ($value >= 50 ? 'warning' : 'danger'));
        $resultColor = fn (string $result): string => match ($result) {
            'detected' => 'success',
            'partial' => 'warning',
            'missed' => 'danger',
            default => 'gray',
        };
        $resultLabel = fn (string $result): string => match ($result) {
            'detected' => __('detection.tests_table.result_detected'),
            'partial' => __('detection.tests_table.result_partial'),
            'missed' => __('detection.tests_table.result_missed'),
            default => __('detection.unknown'),
        };
        $containmentLabel = function (array $test): string {
            if (! $test['containment_attempted']) {
                return __('detection.tests_table.containment_not_attempted');
            }

            return __('detection.tests_table.containment_result', [
                'result' => str_replace('_', ' ', (string) $test['containment_result']),
                'verified' => $test['containment_verified']
                    ? __('detection.tests_table.containment_verified')
                    : __('detection.tests_table.containment_unverified'),
            ]);
        };
    @endphp

    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('detection.eyebrow')"
            :title="__('detection.title')"
            :description="__('detection.description')"
            icon="heroicon-o-shield-exclamation"
        >
            <a href="{{ $links['evidence'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('detection.actions.evidence') }}
            </a>
        </x-grc.page-hero>

        <div class="flex flex-wrap items-center gap-3 text-xs text-gray-500 dark:text-gray-400">
            <span>
                @if ($latest)
                    {{ __('detection.scope.latest', ['time' => $latest->diffForHumans()]) }}
                    ({{ $latest->format('Y-m-d H:i') }} UTC)
                @else
                    {{ __('detection.scope.no_snapshot') }}
                @endif
            </span>
            <span aria-hidden="true">&middot;</span>
            <span>{{ __('detection.scope.tested_only') }}</span>
            @if (($scope['malformed_records'] ?? 0) > 0)
                <span aria-hidden="true">&middot;</span>
                <span>{{ __('detection.scope.malformed', ['count' => $scope['malformed_records']]) }}</span>
            @endif
        </div>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <x-grc.stat-card
                :label="__('detection.stats.coverage')"
                :value="$fmtPercent($detection['validated_behavioural_detection_coverage_percent'])"
                :detail="$detection['finalised_tests'] > 0
                    ? __('detection.stats.coverage_detail', ['detected' => $detection['detected'], 'finalised' => $detection['finalised_tests']])
                    : __('detection.stats.no_finalised')"
                :tone="$tone($detection['validated_behavioural_detection_coverage_percent'])"
                icon="heroicon-o-eye"
            />
            <x-grc.stat-card
                :label="__('detection.stats.missed')"
                :value="$fmtPercent($detection['missed_detection_rate_percent'])"
                :detail="__('detection.stats.missed_detail', ['missed' => $detection['missed'], 'partial' => $detection['partial']])"
                :tone="$detection['missed'] > 0 ? 'danger' : ($detection['finalised_tests'] > 0 ? 'success' : 'neutral')"
                icon="heroicon-o-exclamation-triangle"
            />
            <x-grc.stat-card
                :label="__('detection.stats.context')"
                :value="$fmtPercent($investigation['context_completeness_percent'])"
                :detail="__('detection.stats.context_detail', ['complete' => $investigation['context_complete'], 'assessed' => $investigation['context_assessed']])"
                :tone="$tone($investigation['context_completeness_percent'])"
                icon="heroicon-o-identification"
            />
            <x-grc.stat-card
                :label="__('detection.stats.response')"
                :value="$fmtPercent($response['response_effectiveness_rate_percent'])"
                :detail="$response['containment_attempts'] > 0
                    ? __('detection.stats.response_detail', ['effective' => $response['effective_verified'], 'attempts' => $response['containment_attempts']])
                    : __('detection.stats.no_attempts')"
                :tone="$tone($response['response_effectiveness_rate_percent'])"
                icon="heroicon-o-shield-check"
            />
            <x-grc.stat-card
                :label="__('detection.stats.bdi')"
                :value="$fmtPercent($bdi['composite_percent'])"
                :detail="$bdi['composite_percent'] !== null
                    ? __('detection.stats.bdi_detail')
                    : __('detection.stats.bdi_missing', ['components' => $missingComponents])"
                :tone="$tone($bdi['composite_percent'])"
                icon="heroicon-o-chart-bar"
            />
        </div>

        <div class="grid gap-6 xl:grid-cols-3">
            <x-grc.card :title="__('detection.sections.detection')" :description="__('detection.sections.detection_description')" icon="heroicon-o-eye">
                <dl class="grid grid-cols-2 gap-3 text-xs">
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.metrics.tested_behaviours') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($detection['tested_behaviours']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.metrics.finalised_tests') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($detection['finalised_tests']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.metrics.detected') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-emerald-600 dark:text-emerald-400">{{ number_format($detection['detected']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.metrics.partial') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-amber-600 dark:text-amber-400">{{ number_format($detection['partial']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.metrics.missed') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-rose-600 dark:text-rose-400">{{ number_format($detection['missed']) }}</dd>
                    </div>
                    <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.metrics.unknown_result') }}</dt>
                        <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($detection['unknown']) }}</dd>
                    </div>
                </dl>
                <dl class="mt-4 divide-y divide-gray-100 text-xs dark:divide-white/10">
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.validation_rate') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ $fmtPercent($detection['detection_validation_rate_percent']) }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.observability') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($detection['observability']['complete'], $detection['observability']['assessed'], $detection['observability']['score_percent']) }}
                        </dd>
                    </div>
                </dl>
            </x-grc.card>

            <x-grc.card :title="__('detection.sections.investigation')" :description="__('detection.sections.investigation_description')" icon="heroicon-o-magnifying-glass">
                <dl class="divide-y divide-gray-100 text-xs dark:divide-white/10">
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.decision_accuracy') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($investigation['decision_correct'], $investigation['decision_assessed'], $investigation['decision_accuracy_percent']) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.context_completeness') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($investigation['context_complete'], $investigation['context_assessed'], $investigation['context_completeness_percent']) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.reopen_rate') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($investigation['reopened'], $investigation['reopen_assessed'], $investigation['reopen_rate_percent']) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.evidence_preservation') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($investigation['evidence_preserved'], $investigation['evidence_assessed'], $investigation['evidence_preservation_rate_percent']) }}
                        </dd>
                    </div>
                </dl>
                <h3 class="mt-4 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    {{ __('detection.metrics.context_dimensions') }}
                </h3>
                <div class="mt-2 grid grid-cols-2 gap-2 text-xs">
                    @foreach (['identity', 'asset', 'process', 'network'] as $dimension)
                        <div class="flex items-center justify-between gap-2 rounded-lg bg-gray-50 px-2.5 py-2 dark:bg-white/5">
                            <span class="text-gray-600 dark:text-gray-300">{{ __('detection.context_dimensions.'.$dimension) }}</span>
                            <span class="font-semibold tabular-nums text-gray-950 dark:text-white">
                                {{ number_format($investigation['context_dimensions'][$dimension] ?? 0) }} / {{ number_format($investigation['context_assessed']) }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </x-grc.card>

            <x-grc.card :title="__('detection.sections.response')" :description="__('detection.sections.response_description')" icon="heroicon-o-shield-check">
                <dl class="divide-y divide-gray-100 text-xs dark:divide-white/10">
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.containment_attempts') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($response['containment_attempts']) }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.containment_verified') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($response['containment_verified']) }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.response_effectiveness') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($response['effective_verified'], $response['containment_attempts'], $response['response_effectiveness_rate_percent']) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.containment_verification') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($response['containment_verified'], $response['containment_attempts'], $response['containment_verification_rate_percent']) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.containment_time') }}</dt>
                        <dd class="text-right font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ __('detection.metrics.containment_time_value', [
                                'median' => $response['detection_to_containment_seconds']['median'] === null ? __('detection.unknown') : rtrim(rtrim(number_format((float) $response['detection_to_containment_seconds']['median'], 1), '0'), '.'),
                                'p90' => $response['detection_to_containment_seconds']['p90'] === null ? __('detection.unknown') : rtrim(rtrim(number_format((float) $response['detection_to_containment_seconds']['p90'], 1), '0'), '.'),
                                'sample' => $response['detection_to_containment_seconds']['sample'],
                            ]) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.recurrence') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">
                            {{ $fmtRatio($response['recurrence_after_remediation'], $response['recurrence_assessed'], $response['recurrence_after_remediation_rate_percent']) }}
                        </dd>
                    </div>
                </dl>
            </x-grc.card>
        </div>

        <x-grc.card :title="__('detection.sections.bdi')" :description="__('detection.sections.bdi_description')" icon="heroicon-o-chart-bar">
            <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_18rem]">
                <div class="space-y-3">
                    @foreach (['observability', 'recognition', 'investigation', 'response'] as $component)
                        @php($score = $bdi['components'][$component] ?? null)
                        <div class="grid grid-cols-[8rem_1fr_4rem] items-center gap-3 text-xs">
                            <span class="font-medium text-gray-700 dark:text-gray-200">{{ __('detection.bdi.'.$component) }}</span>
                            <span class="h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                <span class="block h-full rounded-full bg-grcblue-500" style="width: {{ $score === null ? 0 : max(0, min(100, $score)) }}%"></span>
                            </span>
                            <span class="text-right font-semibold tabular-nums text-gray-950 dark:text-white">{{ $fmtPercent($score) }}</span>
                        </div>
                    @endforeach
                </div>
                <div class="rounded-xl bg-gray-50 px-4 py-3 text-xs dark:bg-white/5">
                    <p class="text-gray-500 dark:text-gray-400">{{ __('detection.bdi.composite') }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-gray-950 dark:text-white">{{ $fmtPercent($bdi['composite_percent']) }}</p>
                    <p class="mt-1 leading-5 text-gray-500 dark:text-gray-400">
                        {{ $bdi['composite_percent'] === null ? __('detection.bdi.composite_unknown') : __('detection.stats.bdi_detail') }}
                    </p>
                </div>
            </div>
            <p class="mt-4 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __('detection.bdi.note') }}</p>
        </x-grc.card>

        <x-grc.card :title="__('detection.sections.tests')" :description="__('detection.sections.tests_description')" icon="heroicon-o-beaker">
            @if ($tests === [])
                <x-grc.empty-state
                    icon="heroicon-o-beaker"
                    :title="__('detection.tests_table.empty_heading')"
                    :description="__('detection.tests_table.empty_description')"
                    :action-label="__('detection.actions.evidence')"
                    :action-url="$links['evidence']"
                />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.test') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.behaviour') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.source') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.result') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.latency') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.context') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.decision') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.response') }}</th>
                                <th class="py-2 pr-3">{{ __('detection.tests_table.collected') }}</th>
                                <th class="py-2">{{ __('detection.tests_table.evidence') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($tests as $test)
                                <tr>
                                    <td class="max-w-xs py-2.5 pr-3 font-mono text-[11px] text-gray-950 dark:text-white">
                                        <span class="block truncate" title="{{ $test['external_id'] }}">{{ $test['external_id'] }}</span>
                                    </td>
                                    <td class="py-2.5 pr-3 font-mono text-gray-700 dark:text-gray-200">{{ $test['behaviour_id'] ?: __('detection.unknown') }}</td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">
                                        {{ $test['test_source'] ?: __('detection.unknown') }}
                                        @if ($test['framework'] !== '')
                                            <span class="block text-[11px] text-gray-400">{{ $test['framework'] }}</span>
                                        @endif
                                    </td>
                                    <td class="py-2.5 pr-3">
                                        <x-filament::badge :color="$resultColor($test['result'])">{{ $resultLabel($test['result']) }}</x-filament::badge>
                                    </td>
                                    <td class="py-2.5 pr-3 tabular-nums text-gray-600 dark:text-gray-300">
                                        {{ $test['latency_seconds'] === null ? __('detection.unknown') : __('detection.tests_table.latency_seconds', ['seconds' => rtrim(rtrim(number_format($test['latency_seconds'], 1), '0'), '.')]) }}
                                    </td>
                                    <td class="py-2.5 pr-3">
                                        <x-filament::badge :color="$test['context_complete'] ? 'success' : 'warning'">
                                            {{ $test['context_complete'] ? __('detection.tests_table.context_complete') : __('detection.tests_table.context_incomplete') }}
                                        </x-filament::badge>
                                        <span class="mt-1 block text-[11px] text-gray-400">{{ count(array_filter($test['context'])) }}/4</span>
                                    </td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">
                                        <span class="block max-w-[10rem] truncate">{{ $test['decision'] !== '' ? str_replace('_', ' ', $test['decision']) : __('detection.unknown') }}</span>
                                        <span class="text-[11px] text-gray-400">
                                            @if ($test['decision_correct'] === true)
                                                {{ __('detection.tests_table.decision_correct') }}
                                            @elseif ($test['decision_correct'] === false)
                                                {{ __('detection.tests_table.decision_incorrect') }}
                                            @else
                                                {{ __('detection.tests_table.decision_unjudged') }}
                                            @endif
                                        </span>
                                    </td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">{{ $containmentLabel($test) }}</td>
                                    <td class="py-2.5 pr-3 text-gray-600 dark:text-gray-300">
                                        @if ($test['collected_at'])
                                            <span class="block">{{ $test['collected_at']->format('Y-m-d H:i') }}</span>
                                            <span class="text-[11px] text-gray-400">{{ $test['collected_at']->diffForHumans() }}</span>
                                        @else
                                            {{ __('detection.unknown') }}
                                        @endif
                                    </td>
                                    <td class="py-2.5">
                                        <a href="{{ $test['evidence_url'] }}" class="font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                            {{ __('detection.tests_table.view') }}
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-grc.card>

        <div class="grid gap-6 xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
            <x-grc.card :title="__('detection.sections.posture')" :description="__('detection.sections.posture_description')" icon="heroicon-o-fire">
                @if ($posture === null)
                    <x-grc.empty-state
                        icon="heroicon-o-fire"
                        :title="__('detection.posture.no_posture_heading')"
                        :description="__('detection.posture.no_posture_description')"
                        :action-label="__('detection.actions.evidence')"
                        :action-url="$links['evidence']"
                    />
                @else
                    <div class="flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                        @if ($posture['captured_at'])
                            <span>{{ __('detection.posture.snapshot', ['time' => $posture['captured_at']->format('Y-m-d H:i')]) }}</span>
                        @endif
                        @if ($posture['received_at'])
                            <span aria-hidden="true">&middot;</span>
                            <span>{{ __('detection.posture.received', ['time' => $posture['received_at']->diffForHumans()]) }}</span>
                        @endif
                        <span aria-hidden="true">&middot;</span>
                        <a href="{{ $posture['evidence_url'] }}" class="font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                            {{ __('detection.posture.evidence_link') }}
                        </a>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center gap-3 rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                        <span class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('detection.posture.validation') }}</span>
                        <x-filament::badge :color="$posture['validation']['status_color'] ?? 'gray'">
                            {{ $posture['validation']['status_label'] ?? __('detection.unknown') }}
                        </x-filament::badge>
                        @if ($posture['validation'] !== null)
                            <span class="text-xs text-gray-600 dark:text-gray-300">
                                {{ __('detection.posture.checks', ['passed' => $posture['validation']['checks_passed'], 'total' => $posture['validation']['checks_total']]) }}
                            </span>
                            @if ($posture['validation']['evaluated_at'])
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('detection.posture.evaluated', ['time' => $posture['validation']['evaluated_at']->diffForHumans()]) }}</span>
                            @endif
                        @else
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('detection.posture.no_validation') }}</span>
                        @endif
                        @if ($posture['rule_version'] !== null)
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('detection.posture.rule_version', ['version' => $posture['rule_version']]) }}</span>
                        @endif
                        @if ($posture['control_url'] && $posture['control_code'] !== '')
                            <a href="{{ $posture['control_url'] }}" class="ml-auto text-xs font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                                {{ $posture['control_code'] }} &rarr;
                            </a>
                        @endif
                    </div>

                    <dl class="mt-4 grid gap-3 text-xs sm:grid-cols-2">
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.posture.canary') }}</dt>
                            <dd class="mt-1 font-semibold tabular-nums text-gray-950 dark:text-white">
                                @if ($posture['canary']['intact'] !== null && $posture['canary']['configured'] !== null)
                                    {{ __('detection.posture.canary_value', ['intact' => $posture['canary']['intact'], 'configured' => $posture['canary']['configured']]) }}
                                @else
                                    {{ __('detection.unknown') }}
                                @endif
                            </dd>
                            <dd class="mt-1 text-gray-500 dark:text-gray-400">
                                @if ($posture['canary']['missing'] !== null && $posture['canary']['modified'] !== null)
                                    {{ __('detection.posture.canary_detail', ['missing' => $posture['canary']['missing'], 'modified' => $posture['canary']['modified']]) }}
                                @else
                                    {{ __('detection.unknown') }}
                                @endif
                            </dd>
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.posture.fim_realtime') }}</dt>
                            <dd class="mt-1 font-semibold text-gray-950 dark:text-white">{{ $boolLabel($posture['canary']['fim_realtime']) }}</dd>
                            <dd class="mt-1 text-gray-500 dark:text-gray-400">
                                {{ __('detection.posture.endpoint_agents') }}: {{ $fmtInt($posture['canary']['endpoint_agents']) }}
                            </dd>
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.posture.sensors') }}</dt>
                            <dd class="mt-1 font-semibold text-gray-950 dark:text-white">
                                @if ($posture['sensors']['active'] !== null && $posture['sensors']['total'] !== null)
                                    {{ __('detection.posture.sensors_value', [
                                        'active' => $posture['sensors']['active'],
                                        'total' => $posture['sensors']['total'],
                                        'percent' => $posture['sensors']['coverage_percent'] !== null ? rtrim(rtrim(number_format($posture['sensors']['coverage_percent'], 1), '0'), '.') : __('detection.unknown'),
                                    ]) }}
                                @else
                                    {{ __('detection.unknown') }}
                                @endif
                            </dd>
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.posture.opnsense') }}</dt>
                            <dd class="mt-1 font-semibold text-gray-950 dark:text-white">
                                @if ($posture['opnsense']['agents_active'] !== null && $posture['opnsense']['filterlog_recent'] !== null)
                                    {{ __('detection.posture.opnsense_value', [
                                        'active' => $posture['opnsense']['agents_active'],
                                        'filterlog' => $posture['opnsense']['filterlog_recent'],
                                    ]) }}
                                @else
                                    {{ __('detection.unknown') }}
                                @endif
                            </dd>
                            @if ($posture['opnsense']['filterlog_last_at'])
                                <dd class="mt-1 text-gray-500 dark:text-gray-400">
                                    {{ __('detection.posture.opnsense_last', ['time' => $posture['opnsense']['filterlog_last_at']]) }}
                                </dd>
                            @endif
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.posture.backup') }}</dt>
                            <dd class="mt-1 font-semibold text-gray-950 dark:text-white">
                                @if ($posture['backup']['coverage_percent'] !== null && $posture['backup']['retention_days'] !== null)
                                    {{ __('detection.posture.backup_value', [
                                        'coverage' => rtrim(rtrim(number_format($posture['backup']['coverage_percent'], 1), '0'), '.'),
                                        'retention' => $posture['backup']['retention_days'],
                                    ]) }}
                                @else
                                    {{ __('detection.unknown') }}
                                @endif
                            </dd>
                            <dd class="mt-1 text-gray-500 dark:text-gray-400">
                                {{ __('detection.posture.backup_status') }}:
                                @if ($posture['backup']['last_status_ok'] === null || $posture['backup']['job_status_ok'] === null)
                                    {{ __('detection.unknown') }}
                                @else
                                    {{ $posture['backup']['last_status_ok'] && $posture['backup']['job_status_ok'] ? __('detection.posture.backup_ok') : __('detection.posture.backup_not_ok') }}
                                @endif
                                &middot; {{ __('detection.posture.backup_stale') }}: {{ $boolLabel($posture['backup']['stale']) }}
                            </dd>
                            @if ($posture['backup']['last_backup_age_hours'] !== null)
                                <dd class="mt-1 text-gray-500 dark:text-gray-400">
                                    {{ __('detection.posture.backup_age', ['hours' => rtrim(rtrim(number_format($posture['backup']['last_backup_age_hours'], 1), '0'), '.')]) }}
                                </dd>
                            @endif
                        </div>
                        <div class="rounded-xl bg-gray-50 px-3 py-2.5 dark:bg-white/5">
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('detection.posture.backup_tamper') }} / {{ __('detection.posture.backup_restore') }}</dt>
                            <dd class="mt-1 font-semibold text-gray-950 dark:text-white">{{ $boolMeasured($posture['backup']['tamper_protected']) }}</dd>
                            <dd class="mt-1 text-gray-500 dark:text-gray-400">{{ $boolMeasured($posture['backup']['restore_verified']) }}</dd>
                            @if ($posture['backup']['restore_verified_age_hours'] !== null)
                                <dd class="mt-1 text-gray-500 dark:text-gray-400">
                                    {{ __('detection.posture.backup_restore_age', ['hours' => rtrim(rtrim(number_format($posture['backup']['restore_verified_age_hours'], 1), '0'), '.')]) }}
                                </dd>
                            @endif
                        </div>
                    </dl>
                @endif
            </x-grc.card>

            <x-grc.card :title="__('detection.sections.automation')" :description="__('detection.sections.automation_description')" icon="heroicon-o-arrow-path">
                <div class="rounded-xl bg-gray-50 px-3 py-3 text-xs leading-5 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                    {{ __('detection.sections.automation_evidence') }}
                </div>
                <dl class="mt-4 divide-y divide-gray-100 text-xs dark:divide-white/10">
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.metrics.tested_behaviours') }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ number_format($detection['tested_behaviours']) }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3 py-2">
                        <dt class="text-gray-600 dark:text-gray-300">{{ __('detection.scope.latest', ['time' => $latest ? $latest->diffForHumans() : __('detection.unknown')]) }}</dt>
                        <dd class="font-semibold tabular-nums text-gray-950 dark:text-white">{{ $latest ? $latest->format('Y-m-d H:i') : __('detection.unknown') }}</dd>
                    </div>
                </dl>
                <div class="mt-4">
                    <a href="{{ $links['evidence'] }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                        {{ __('detection.actions.evidence') }} &rarr;
                    </a>
                </div>
            </x-grc.card>
        </div>
    </div>
</x-filament-panels::page>
