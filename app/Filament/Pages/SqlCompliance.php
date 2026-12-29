<?php

namespace App\Filament\Pages;

use App\Enums\EvidenceSourceType;
use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Filament\Resources\DataAssetResource;
use App\Models\CommandCentreAction;
use App\Models\DataAsset;
use App\Models\EvidenceSource;
use App\Models\User;
use App\Services\CommandCentre\CommandCentreAuthorizer;
use App\Services\Connectivity\ApiConversationRecorder;
use App\Services\Data\SqlComplianceReview;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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

        $user = auth()->user();
        $collectDecision = app(CommandCentreAuthorizer::class)->decide(
            $user instanceof User ? $user : null,
            'run_collection',
        );

        return [
            'rows' => $rows,
            'totalRows' => count($overview['rows']),
            'filteredRows' => count($rows),
            'summary' => $overview['summary'],
            'canReview' => $this->canReview(),
            'canCollect' => $collectDecision->allowed,
            'collectionBlockedReason' => $user instanceof User
                && $user->isAdmin()
                && ! $collectDecision->allowed
                ? $collectDecision->reasonLabel()
                : null,
            'links' => [
                'data_assets' => DataAssetResource::getUrl(),
                'data_posture' => DataPosture::getUrl(),
            ],
        ];
    }

    public function exportReviews(): StreamedResponse
    {
        $rows = app(SqlComplianceReview::class)->overview()['rows'];
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RuntimeException(__('sql_compliance.notifications.collection_failed'));
        }

        fputcsv($handle, [
            'Service',
            'Database',
            'Review status',
            'Schemas',
            'Tables',
            'Columns',
            'Sensitive tables',
            'Owner coverage %',
            'Classification coverage %',
            'Suggested classification',
            'Suggested sensitivity',
            'Suggested data types',
            'Rationale',
            'Reviewer',
            'Reviewed at',
            'Catalog collected at',
            'Catalog updated since review',
        ]);

        foreach ($rows as $row) {
            $suggestion = $row['suggestion'];

            fputcsv($handle, [
                $this->csvCell($row['service']),
                $this->csvCell($row['database']),
                $this->csvCell($row['status']),
                $row['schemas'],
                $row['tables'],
                $row['columns'],
                $row['sensitive'],
                $row['owner_percent'] ?? '',
                $row['classified_percent'] ?? '',
                $this->csvCell($suggestion['classification_label'] ?? ''),
                $this->csvCell($suggestion['sensitivity_label'] ?? ''),
                $this->csvCell(implode('; ', $suggestion['data_type_labels'] ?? [])),
                $this->csvCell(implode('; ', $suggestion['rationale'] ?? [])),
                $this->csvCell($row['reviewed_by'] ?? ''),
                $row['reviewed_at']?->toIso8601String() ?? '',
                $row['collected_at']?->toIso8601String() ?? '',
                $row['catalog_updated_since_review'] ? 'yes' : 'no',
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return response()->streamDownload(
            function () use ($csv): void {
                echo $csv;
            },
            'sql-compliance-'.now()->format('Y-m-d').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    public function collectCatalog(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        $action = 'run_collection';
        $decision = app(CommandCentreAuthorizer::class)->decide($user, $action);

        if (! $decision->allowed) {
            $this->recordAction($user, $action, 'denied', $decision->reasonLabel());

            Notification::make()
                ->title(__('command_centre.action_notifications.denied_title'))
                ->body($decision->reasonLabel())
                ->danger()
                ->send();

            return;
        }

        $throttleKey = 'command-centre:'.$action.':'.$user->getKey();

        if (! Cache::add($throttleKey, true, now()->addSeconds(10))) {
            Notification::make()
                ->title(__('command_centre.action_notifications.throttled'))
                ->warning()
                ->send();

            return;
        }

        try {
            $source = EvidenceSource::query()
                ->where('type', EvidenceSourceType::OpenMetadata)
                ->where('enabled', true)
                ->orderBy('id')
                ->first();

            if (! $source instanceof EvidenceSource) {
                throw new RuntimeException(__('sql_compliance.notifications.no_catalog_source'));
            }

            $exit = Artisan::call('opengrc:evidence:collect', ['--source' => $source->getKey()]);

            if ($exit !== 0) {
                throw new RuntimeException(__('sql_compliance.notifications.collection_failed'));
            }

            $this->selected = [];
            $detail = __('sql_compliance.notifications.collected');
            $this->recordAction($user, $action, 'succeeded', $detail);

            Notification::make()
                ->title($detail)
                ->success()
                ->send();
        } catch (Throwable $exception) {
            $detail = app(ApiConversationRecorder::class)->sanitizeError($exception->getMessage());
            $this->recordAction($user, $action, 'failed', $detail);

            Notification::make()
                ->title(__('command_centre.action_notifications.failed_title'))
                ->body($detail)
                ->danger()
                ->send();
        }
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

    private function csvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function recordAction(User $user, string $action, string $outcome, string $detail): void
    {
        try {
            CommandCentreAction::create([
                'user_id' => $user->getKey(),
                'action' => $action,
                'service_key' => null,
                'outcome' => $outcome,
                'detail' => mb_substr($detail, 0, 500),
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // The collection result still reaches the operator if auditing fails.
        }
    }
}
