@extends('reports.layout')

@section('content')
    <style>
        @page { size: landscape; margin: 80px 35px 65px 35px; }
        .meta { color: #4b5563; font-size: 8.5pt; margin-bottom: 12px; }
        .small { font-size: 8pt; color: #4b5563; }
    </style>

    <div id="header">
        <table width="100%" style="border: 0; border-collapse: collapse;">
            <tr>
                <td width="50%" style="text-align: left; border: 0; padding: 0;"><b>{{ strtoupper(__('executive_assurance.pdf.title')) }}</b></td>
                <td width="50%" style="text-align: right; border: 0; padding: 0;"><b>{{ strtoupper(__('executive_assurance.pdf.confidential')) }}</b></td>
            </tr>
        </table>
    </div>
    <div id="footer">
        <table width="100%" style="border: 0; border-collapse: collapse;">
            <tr>
                <td width="60%" style="text-align: left; border: 0; padding: 0;">{{ __('executive_assurance.pdf.generated') }}: {{ $report['generated_at']->toDayDateTimeString() }}</td>
                <td width="40%" style="text-align: right; border: 0; padding: 0;" class="page"></td>
            </tr>
        </table>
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
    @endphp

    <h1>{{ __('executive_assurance.pdf.title') }}</h1>
    <p class="meta">
        {{ __('executive_assurance.generated', ['time' => $report['generated_at']->toDayDateTimeString()]) }}
        @if ($govCatalog['last_collected'] ?? null)
            · {{ __('executive_assurance.snapshot', ['time' => $govCatalog['last_collected']->toDayDateTimeString()]) }}
        @endif
    </p>

    <table>
        <tbody>
            <tr>
                <th>{{ __('executive_assurance.stats.assurance') }}</th>
                <td>{{ $assurance ? $assurance['score'].'%' : '—' }}</td>
                <th>{{ __('executive_assurance.stats.controls') }}</th>
                <td>{{ ($controls['total'] ?? 0) > 0 ? round(($controls['effective'] ?? 0) / max(1, $controls['total']) * 100).'%' : '—' }}</td>
                <th>{{ __('executive_assurance.stats.findings') }}</th>
                <td>{{ number_format($report['open_findings'] ?? 0) }}</td>
            </tr>
            <tr>
                <th>{{ __('executive_assurance.stats.zero_trust') }}</th>
                <td>{{ array_key_exists('score', $zt) && $zt['score'] !== null ? $zt['score'].'%' : '—' }}</td>
                <th>{{ __('executive_assurance.stats.dlp') }}</th>
                <td>{{ number_format($dlp['events_24h'] ?? 0) }}</td>
                <th>{{ __('executive_assurance.governance.catalog_tables') }}</th>
                <td>{{ number_format($govCatalog['tables'] ?? 0) }}</td>
            </tr>
        </tbody>
    </table>

    <h2>{{ __('executive_assurance.sections.assurance') }}</h2>
    <table>
        <thead>
            <tr>
                <th>{{ __('executive_assurance.controls.effective') }}</th>
                <th>{{ __('executive_assurance.controls.partial') }}</th>
                <th>{{ __('executive_assurance.controls.ineffective') }}</th>
                <th>{{ __('executive_assurance.controls.unknown') }}</th>
                <th>{{ __('executive_assurance.controls.failed_checks') }}</th>
                <th>{{ __('executive_assurance.controls.unknown_checks') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ $controls['effective'] ?? 0 }}</td>
                <td>{{ $controls['partial'] ?? 0 }}</td>
                <td>{{ $controls['ineffective'] ?? 0 }}</td>
                <td>{{ $controls['unknown'] ?? 0 }}</td>
                <td>{{ $report['failed_checks'] ?? 0 }}</td>
                <td>{{ $report['unknown_checks'] ?? 0 }}</td>
            </tr>
        </tbody>
    </table>

    <h2>{{ __('executive_assurance.sections.risks') }}</h2>
    <p class="small">
        {{ __('executive_assurance.risks.active') }}: {{ $report['risks']['active'] ?? 0 }} ·
        {{ __('executive_assurance.risks.high_residual') }}: {{ $report['risks']['high_residual'] ?? 0 }} ·
        {{ __('executive_assurance.risks.expired_acceptances') }}: {{ $report['risks']['expired_acceptances'] ?? 0 }}
    </p>
    @if (($report['risks']['top'] ?? collect())->isNotEmpty())
        <table>
            <thead>
                <tr>
                    <th>{{ __('executive_assurance.risks.name') }}</th>
                    <th>{{ __('executive_assurance.risks.residual') }}</th>
                    <th>{{ __('executive_assurance.risks.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['risks']['top'] as $risk)
                    <tr>
                        <td>{{ $risk->name }}</td>
                        <td>{{ $risk->residual_risk ?? '—' }}</td>
                        <td>{{ $risk->status?->getLabel() ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>{{ __('executive_assurance.sections.zero_trust') }}</h2>
    <p class="small">
        {{ __('executive_assurance.stats.zero_trust') }}: {{ $zt['score'] ?? '—' }}% ·
        {{ __('executive_assurance.zero_trust.covered', ['covered' => $zt['fully_covered'] ?? 0, 'total' => $zt['services_total'] ?? 0]) }} ·
        {{ __('executive_assurance.zero_trust.checks', ['passed' => $zt['passed'] ?? 0, 'total' => $zt['total'] ?? 0]) }}
    </p>
    <p class="small">
        DLP {{ __('executive_assurance.dlp.blocked') }}: {{ $dlp['blocked_24h'] ?? 0 }} ·
        {{ __('executive_assurance.dlp.flagged') }}: {{ $dlp['flagged_24h'] ?? 0 }} ·
        {{ __('executive_assurance.dlp.unreviewed') }}: {{ $dlp['unreviewed'] ?? 0 }} ·
        {{ __('executive_assurance.dlp.quality_rate') }}: {{ $dlp['quality']['rate'] ?? '—' }}
    </p>

    <h2>{{ __('executive_assurance.sections.governance') }}</h2>
    <table>
        <tbody>
            <tr>
                <th>{{ __('executive_assurance.governance.catalog_tables') }}</th>
                <td>{{ number_format($govCatalog['tables'] ?? 0) }}</td>
                <th>{{ __('executive_assurance.governance.catalog_classified') }}</th>
                <td>{{ $govCatalog['classified_percent'] ?? '—' }}%</td>
                <th>{{ __('executive_assurance.governance.catalog_sensitive') }}</th>
                <td>{{ number_format($govCatalog['sensitive'] ?? 0) }}</td>
            </tr>
            <tr>
                <th>{{ __('executive_assurance.governance.data_quality') }}</th>
                <td>{{ ($govCatalog['quality_pass_rate'] ?? null) !== null ? $govCatalog['quality_pass_rate'].'%' : '—' }}</td>
                <th>{{ __('executive_assurance.governance.sql_pending') }}</th>
                <td>{{ number_format($govSql['pending'] ?? 0) }}</td>
                <th>{{ __('executive_assurance.governance.sql_accepted') }}</th>
                <td>{{ number_format($govSql['accepted'] ?? 0) }}</td>
            </tr>
            <tr>
                <th>{{ __('executive_assurance.governance.assets_total') }}</th>
                <td>{{ number_format($govAssets['total'] ?? 0) }}</td>
                <th>{{ __('executive_assurance.governance.assets_unowned') }}</th>
                <td>{{ number_format($govAssets['unowned'] ?? 0) }}</td>
                <th>{{ __('executive_assurance.governance.assets_unclassified') }}</th>
                <td>{{ number_format($govAssets['unclassified'] ?? 0) }}</td>
            </tr>
        </tbody>
    </table>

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
        <h2>{{ __('executive_assurance.sections.detection') }}</h2>
        <p class="small">
            {{ __('detection.stats.coverage') }}: {{ $detectionPercent($detectionMetrics['validated_behavioural_detection_coverage_percent']) }}
            ({{ $detectionMetrics['detected'] }}/{{ $detectionMetrics['finalised_tests'] }}) &middot;
            {{ __('detection.stats.missed') }}: {{ $detectionPercent($detectionMetrics['missed_detection_rate_percent']) }} &middot;
            {{ __('detection.stats.context') }}: {{ $detectionPercent($detectionInvestigation['context_completeness_percent']) }}
            ({{ $detectionInvestigation['context_complete'] }}/{{ $detectionInvestigation['context_assessed'] }}) &middot;
            {{ __('detection.stats.response') }}: {{ $detectionPercent($detectionResponse['response_effectiveness_rate_percent']) }} &middot;
            BDI: {{ $detectionPercent($detectionBdi['composite_percent']) }}.
            {{ __('detection.scope.tested_only') }}
        </p>
    @endif

    @if (($report['beyond_baseline'] ?? null) !== null)
        @php
            $beyond = $report['beyond_baseline'];
            $beyondEntries = is_array($beyond['entries'] ?? null) ? array_slice($beyond['entries'], 0, 5) : [];
        @endphp
        <h2>{{ __('executive_assurance.sections.beyond_baseline') }}</h2>
        <p class="small">
            {{ __('executive_assurance.beyond_baseline.framework', ['framework' => $beyond['framework']]) }} &middot;
            {{ __('executive_assurance.beyond_baseline.summary', ['count' => $beyond['counts']['beyond_baseline'], 'outcomes' => $beyond['outcomes'], 'percent' => $beyond['coverage_percent']]) }}
        </p>
        @if ($beyondEntries !== [])
            <table>
                <thead>
                    <tr>
                        <th>{{ __('executive_assurance.beyond_baseline.code') }}</th>
                        <th>{{ __('executive_assurance.beyond_baseline.name') }}</th>
                        <th>{{ __('executive_assurance.beyond_baseline.signals') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($beyondEntries as $entry)
                        <tr>
                            <td>{{ $entry['code'] }}</td>
                            <td>{{ $entry['name'] }}</td>
                            <td>{{ collect($entry['signals'])->map(fn (string $signal): string => __('beyond_baseline.signals.'.$signal))->join(' · ') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif

    <h2>{{ __('executive_assurance.sections.findings') }}</h2>
    @if (($report['recent_findings'] ?? []) === [])
        <p>{{ __('executive_assurance.findings.empty') }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>{{ __('executive_assurance.findings.title') }}</th>
                    <th>{{ __('executive_assurance.findings.severity') }}</th>
                    <th>{{ __('executive_assurance.findings.due') }}</th>
                    <th>{{ __('executive_assurance.findings.owner') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['recent_findings'] as $finding)
                    <tr>
                        <td>{{ $finding->title }}</td>
                        <td>{{ $finding->severity?->getLabel() ?? '—' }}</td>
                        <td>{{ $finding->due_at?->toDateString() ?? '—' }}</td>
                        <td>{{ $finding->owner?->name ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <p class="small">{{ __('executive_assurance.pdf.boundary') }}</p>
@endsection
