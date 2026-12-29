<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Filament\Resources\FindingResource;
use App\Filament\Resources\RiskResource;
use App\Services\Data\ExecutiveAssuranceReport as ExecutiveAssuranceReportService;
use BackedEnum;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Pages\Page;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Executive assurance snapshot combining programme, risk, zero-trust, DLP and
 * data-governance aggregates. The page and PDF are aggregate-only.
 */
class ExecutiveAssuranceReport extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Assurance';

    protected static ?int $navigationSort = 45;

    protected static ?string $slug = 'executive-assurance-report';

    protected string $view = 'filament.pages.executive-assurance-report';

    public static function getNavigationLabel(): string
    {
        return __('executive_assurance.navigation');
    }

    public function getTitle(): string
    {
        return __('executive_assurance.title');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'report' => app(ExecutiveAssuranceReportService::class)->build(auth()->user()),
            'links' => [
                'governance' => DataGovernanceReport::getUrl(),
                'matrix' => FrameworkMatrix::getUrl(),
                'command_centre' => Dashboard::getUrl(),
                'risks' => RiskResource::getUrl(),
                'findings' => FindingResource::getUrl(),
            ],
        ];
    }

    public function downloadPdf(): StreamedResponse
    {
        $report = app(ExecutiveAssuranceReportService::class)->build(auth()->user());
        $pdf = Pdf::loadView('reports.executive-assurance', ['report' => $report])->setPaper('a4', 'landscape');

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'executive-assurance-report-'.now()->format('Y-m-d').'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }
}
