<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Filament\Resources\DataAssetResource;
use App\Models\DataAsset;
use App\Models\User;
use App\Services\Data\SqlComplianceReview;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * SQL compliance review over OpenMetadata database metadata.
 *
 * This is a compliance surface, not a database manager: it never accepts SQL
 * credentials, connects to a database or displays rows. A reviewer accepts or
 * dismisses catalog-derived suggestions, and acceptance records a DataAsset.
 */
class SqlCompliance extends Page
{
    use UsesDashboardHero;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static string|\UnitEnum|null $navigationGroup = 'Exposure';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'sql-compliance';

    protected string $view = 'filament.pages.sql-compliance';

    public string $search = '';

    public string $statusFilter = 'all';

    /** @var array<int, string> */
    public array $selected = [];

    public static function getNavigationLabel(): string
    {
        return __('sql_compliance.navigation');
    }

    public function getTitle(): string
    {
        return __('sql_compliance.title');
    }

    public function canReview(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && Gate::forUser($user)->allows('create', DataAsset::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $overview = app(SqlComplianceReview::class)->overview();
        $rows = $overview['rows'];
        $search = strtolower(trim($this->search));
        $statusFilter = $this->statusFilter;

        $rows = array_values(array_filter($rows, function (array $row) use ($search, $statusFilter): bool {
            if ($statusFilter === 'stale') {
                if (! $row['stale']) {
                    return false;
                }
            } elseif ($statusFilter !== 'all' && $row['status'] !== $statusFilter) {
                return false;
            }

            if ($search === '') {
                return true;
            }

            $haystack = implode(' ', [
                (string) $row['service'],
                (string) $row['database'],
                (string) ($row['suggestion']['classification_label'] ?? ''),
            ]);

            return str_contains(strtolower($haystack), $search);
        }));

        return [
            'rows' => $rows,
            'totalRows' => count($overview['rows']),
            'filteredRows' => count($rows),
            'summary' => $overview['summary'],
            'canReview' => $this->canReview(),
            'links' => [
                'data_assets' => DataAssetResource::getUrl(),
                'data_posture' => DataPosture::getUrl(),
            ],
        ];
    }

    public function selectAllPending(): void
    {
        $this->authorizeReviewer();

        $this->selected = collect(app(SqlComplianceReview::class)->overview()['rows'])
            ->where('status', 'pending')
            ->pluck('key')
            ->map(fn (mixed $key): string => (string) $key)
            ->values()
            ->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function accept(string $key): void
    {
        $user = $this->authorizeReviewer();

        try {
            $result = app(SqlComplianceReview::class)->accept($key, $user);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        $this->selected = array_values(array_diff($this->selected, [$key]));

        $notification = Notification::make()
            ->title($result['created']
                ? __('sql_compliance.notifications.accepted')
                : __('sql_compliance.notifications.already_accepted'))
            ->body($result['asset']->name);

        if ($result['created']) {
            $notification->success();
        } else {
            $notification->info();
        }

        $notification->send();
    }

    public function acceptSelected(): void
    {
        $user = $this->authorizeReviewer();
        $keys = array_values(array_unique(array_filter(
            $this->selected,
            fn (mixed $key): bool => is_string($key) && $key !== '',
        )));

        if ($keys === []) {
            Notification::make()
                ->title(__('sql_compliance.notifications.select_first'))
                ->warning()
                ->send();

            return;
        }

        $result = app(SqlComplianceReview::class)->acceptMany($keys, $user);
        $this->selected = [];

        if ($result['accepted'] === 0) {
            Notification::make()
                ->title(__('sql_compliance.notifications.none_accepted'))
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('sql_compliance.notifications.selected_accepted', ['count' => $result['accepted']]))
            ->body($result['skipped'] > 0
                ? __('sql_compliance.notifications.selected_skipped', ['count' => $result['skipped']])
                : __('sql_compliance.notifications.selected_body'))
            ->success()
            ->send();
    }

    public function dismiss(string $key): void
    {
        $user = $this->authorizeReviewer();

        try {
            app(SqlComplianceReview::class)->dismiss($key, $user);
        } catch (InvalidArgumentException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        $this->selected = array_values(array_diff($this->selected, [$key]));

        Notification::make()
            ->title(__('sql_compliance.notifications.dismissed'))
            ->success()
            ->send();
    }

    private function authorizeReviewer(): User
    {
        $user = auth()->user();

        abort_unless(
            $user instanceof User && Gate::forUser($user)->allows('create', DataAsset::class),
            403,
        );

        return $user;
    }
}
