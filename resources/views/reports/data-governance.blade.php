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
                <td width="50%" style="text-align: left; border: 0; padding: 0;"><b>{{ strtoupper(__('data_governance_report.pdf.title')) }}</b></td>
                <td width="50%" style="text-align: right; border: 0; padding: 0;"><b>{{ strtoupper(__('data_governance_report.pdf.confidential')) }}</b></td>
            </tr>
        </table>
    </div>

    <div id="footer">
        <table width="100%" style="border: 0; border-collapse: collapse;">
            <tr>
                <td width="60%" style="text-align: left; border: 0; padding: 0;">{{ __('data_governance_report.pdf.generated') }}: {{ $report['generated_at']->toDayDateTimeString() }}</td>
                <td width="40%" style="text-align: right; border: 0; padding: 0;" class="page"></td>
            </tr>
        </table>
    </div>

    <h1>{{ __('data_governance_report.pdf.title') }}</h1>
    <p class="meta">
        {{ __('data_governance_report.generated', ['time' => $report['generated_at']->toDayDateTimeString()]) }}
        @if ($report['catalog']['last_collected'])
            · {{ __('data_governance_report.snapshot', ['time' => $report['catalog']['last_collected']->toDayDateTimeString()]) }}
        @else
            · {{ __('data_governance_report.no_snapshot') }}
        @endif
    </p>

    <h2>{{ __('data_governance_report.pdf.catalog') }}</h2>
    @if (! $report['catalog']['configured'])
        <p>{{ __('data_governance_report.catalog.not_configured') }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>{{ __('data_governance_report.catalog.service') }}</th>
                    <th>{{ __('data_governance_report.catalog.type') }}</th>
                    <th>{{ __('data_governance_report.catalog.tables') }}</th>
                    <th>{{ __('data_governance_report.catalog.columns') }}</th>
                    <th>{{ __('data_governance_report.catalog.owned') }}</th>
                    <th>{{ __('data_governance_report.catalog.classified') }}</th>
                    <th>{{ __('data_governance_report.catalog.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['catalog']['services'] as $service)
                    <tr>
                        <td>{{ $service['name'] }}</td>
                        <td>{{ $service['type'] }}</td>
                        <td>{{ number_format($service['tables']) }}</td>
                        <td>{{ number_format($service['columns']) }}</td>
                        <td>{{ $service['owned_percent'] ?? '—' }}%</td>
                        <td>{{ $service['classified_percent'] ?? '—' }}%</td>
                        <td>{{ $service['status'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="small">
            {{ __('data_governance_report.stats.classification') }}:
            {{ __('data_governance_report.stats.classification_detail', [
                'classified' => number_format($report['catalog']['classified']),
                'total' => number_format($report['catalog']['tables']),
                'sensitive' => number_format($report['catalog']['sensitive']),
            ]) }}
            @if (($report['catalog']['test_cases'] ?? 0) > 0)
                · {{ __('data_governance_report.catalog.quality', [
                    'tests' => number_format($report['catalog']['test_cases']),
                    'failed' => number_format($report['catalog']['quality_failed'] ?? 0),
                    'rate' => $report['catalog']['quality_pass_rate'] ?? '—',
                ]) }}
            @else
                · {{ __('data_governance_report.catalog.quality_unknown') }}
            @endif
        </p>
    @endif

    <h2>{{ __('data_governance_report.pdf.sql') }}</h2>
    @if ($report['sql']['rows'] === [])
        <p>{{ __('data_governance_report.sql.empty') }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>{{ __('data_governance_report.sql.database') }}</th>
                    <th>{{ __('data_governance_report.sql.service') }}</th>
                    <th>{{ __('data_governance_report.sql.tables') }}</th>
                    <th>{{ __('data_governance_report.sql.sensitive') }}</th>
                    <th>{{ __('data_governance_report.sql.suggestion') }}</th>
                    <th>{{ __('data_governance_report.sql.sensitivity') }}</th>
                    <th>{{ __('data_governance_report.sql.status') }}</th>
                    <th>{{ __('data_governance_report.sql.reviewer') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['sql']['rows'] as $row)
                    <tr>
                        <td>{{ $row['database'] }}</td>
                        <td>{{ $row['service'] }}</td>
                        <td>{{ number_format($row['tables']) }}</td>
                        <td>{{ number_format($row['sensitive']) }}</td>
                        <td>{{ $row['suggestion']['classification_label'] ?? '—' }}</td>
                        <td>{{ $row['suggestion']['sensitivity_label'] ?? '—' }}</td>
                        <td>{{ __('data_governance_report.sql.statuses.'.$row['status']) }}</td>
                        <td>{{ $row['reviewed_by'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>{{ __('data_governance_report.pdf.assets') }}</h2>
    <table>
        <tbody>
            <tr>
                <th>{{ __('data_governance_report.assets.total') }}</th>
                <td>{{ number_format($report['assets']['total']) }}</td>
                <th>{{ __('data_governance_report.assets.active') }}</th>
                <td>{{ number_format($report['assets']['active']) }}</td>
                <th>{{ __('data_governance_report.assets.catalog_tables') }}</th>
                <td>{{ number_format($report['assets']['catalog_tables']) }}</td>
            </tr>
            <tr>
                <th>{{ __('data_governance_report.assets.sql_databases') }}</th>
                <td>{{ number_format($report['assets']['sql_databases']) }}</td>
                <th>{{ __('data_governance_report.assets.unowned') }}</th>
                <td>{{ number_format($report['assets']['unowned']) }}</td>
                <th>{{ __('data_governance_report.assets.unclassified') }}</th>
                <td>{{ number_format($report['assets']['unclassified']) }}</td>
            </tr>
            <tr>
                <th>{{ __('data_governance_report.assets.missing_criticality') }}</th>
                <td>{{ number_format($report['assets']['missing_criticality']) }}</td>
                <th>{{ __('data_governance_report.assets.missing_regimes') }}</th>
                <td>{{ number_format($report['assets']['missing_regimes']) }}</td>
                <th>{{ __('data_governance_report.assets.manual') }}</th>
                <td>{{ number_format($report['assets']['manual']) }}</td>
            </tr>
        </tbody>
    </table>

    <h2>{{ __('data_governance_report.pdf.trends') }}</h2>
    @if ($report['trends'] === [])
        <p>{{ __('data_governance_report.trends.empty') }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>{{ __('data_governance_report.trends.date') }}</th>
                    <th>{{ __('data_governance_report.trends.tables') }}</th>
                    <th>{{ __('data_governance_report.trends.owned') }}</th>
                    <th>{{ __('data_governance_report.trends.classified') }}</th>
                    <th>{{ __('data_governance_report.trends.sensitive') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['trends'] as $point)
                    <tr>
                        <td>{{ $point['date'] }}</td>
                        <td>{{ number_format($point['tables']) }}</td>
                        <td>{{ $point['owned_percent'] ?? '—' }}%</td>
                        <td>{{ $point['classified_percent'] ?? '—' }}%</td>
                        <td>{{ number_format($point['sensitive']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <p class="small">{{ __('data_governance_report.pdf.boundary') }}</p>
@endsection
