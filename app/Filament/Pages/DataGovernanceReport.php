<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Filament\Resources\DataAssetResource;
use App\Services\Data\DataGovernanceReport as DataGovernanceReportService;
use BackedEnum;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Printable and PDF data-governance report with snapshot freshness.
 *
 * It aggregates catalog coverage, SQL review status, register gaps and
 * append-only trend snapshots. No credentials, rows or DLP matched values are
 * included.
 */
class DataGovernanceReport extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'Exposure';

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'data-governance-report';

    protected string $view = 'filament.pages.data-governance-report';

    public static function getNavigationLabel(): string
    {
        return __('data_governance_report.navigation');
    }

    public function getTitle(): string
    {
        return __('data_governance_report.title');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadPdf')
                ->label(__('data_governance_report.actions.download_pdf'))
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => $this->downloadPdf()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'report' => app(DataGovernanceReportService::class)->build(),
            'links' => [
                'sql' => SqlCompliance::getUrl(),
                'assets' => DataAssetResource::getUrl(),
                'posture' => DataPosture::getUrl(),
            ],
        ];
    }

    public function downloadPdf(): StreamedResponse
    {
        $report = app(DataGovernanceReportService::class)->build();
        $pdf = Pdf::loadView('reports.data-governance', ['report' => $report])->setPaper('a4', 'landscape');

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'data-governance-report-'.now()->format('Y-m-d').'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }
}
