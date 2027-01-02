<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Models\CanonicalFramework;
use App\Services\Assurance\BeyondBaselineReport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * Read-only highlight of outcomes that exceed the minimum assurance baseline.
 *
 * It does not create a new score or compliance claim: every card is derived
 * from the same canonical coverage and validation data shown in the assurance
 * matrix and links back to the outcome's evidence.
 */
class BeyondBaseline extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static string|\UnitEnum|null $navigationGroup = 'Assurance';

    protected static ?int $navigationSort = 16;

    protected static ?string $slug = 'beyond-baseline';

    protected string $view = 'filament.pages.beyond-baseline';

    #[Url]
    public ?string $framework = null;

    /**
     * @var array<string, string>
     */
    public array $frameworks = [];

    public static function getNavigationLabel(): string
    {
        return __('beyond_baseline.navigation');
    }

    public function getTitle(): string
    {
        return __('beyond_baseline.title');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('matrix')
                ->label(__('beyond_baseline.actions.matrix'))
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->url(fn (): string => FrameworkMatrix::getUrl(['framework' => $this->framework])),

            Action::make('architecture')
                ->label(__('beyond_baseline.actions.architecture'))
                ->icon('heroicon-o-building-office-2')
                ->color('gray')
                ->url(fn (): string => SecurityArchitecture::getUrl(['framework' => $this->framework])),
        ];
    }

    public function mount(): void
    {
        $this->frameworks = CanonicalFramework::query()
            ->orderBy('priority')
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all();

        if (blank($this->framework) || ! array_key_exists((string) $this->framework, $this->frameworks)) {
            $this->framework = array_key_first($this->frameworks);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $report = null;

        if (filled($this->framework) && array_key_exists((string) $this->framework, $this->frameworks)) {
            $report = app(BeyondBaselineReport::class)->forFramework((string) $this->framework);
        }

        return [
            'report' => $report,
            'selectedFramework' => $this->framework,
        ];
    }
}
