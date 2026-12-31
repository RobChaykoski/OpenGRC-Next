<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Filament\Resources\EvidenceRecordResource;
use App\Models\EvidenceRecord;
use App\Services\Detection\DetectionPostureOverview;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;

/**
 * Live detection assurance scorecard (ADR 0081).
 *
 * The page is a read-only projection over evidence records, validation results
 * and the latest ransomware posture snapshot. It never stores a second copy of
 * a number and never turns a missing population into zero.
 */
class DetectionEfficacy extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-exclamation';

    protected static string|\UnitEnum|null $navigationGroup = 'Assurance';

    protected static ?int $navigationSort = 15;

    protected static ?string $slug = 'detection-efficacy';

    protected string $view = 'filament.pages.detection-efficacy';

    public static function getNavigationLabel(): string
    {
        return __('detection.navigation');
    }

    public function getTitle(): string
    {
        return __('detection.title');
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && Gate::allows('viewAny', EvidenceRecord::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            ...app(DetectionPostureOverview::class)->build(),
            'links' => [
                'evidence' => EvidenceRecordResource::getUrl('index', panel: 'app'),
            ],
        ];
    }
}
