<?php

namespace App\Filament\Pages;

use App\Enums\ControlStatus;
use App\Enums\FindingStatus;
use App\Filament\Pages\Concerns\UsesDashboardHero;
use App\Filament\Resources\ControlResource;
use App\Filament\Resources\FindingResource;
use App\Models\CanonicalControl;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\EvidenceRecord;
use App\Models\Finding;
use App\Models\Implementation;
use App\Models\Risk;
use App\Services\Scoping\CanonicalOutcomeCoverage;
use App\Support\Evidence\EvidenceTypeLabel;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

/**
 * The common-control card.
 *
 * One canonical outcome, the imported requirements that map to it, the evidence
 * behind them and the findings they carry. It reports what exists; it never
 * invents an effectiveness percentage. "Coverage" is the share of linked
 * requirements that have evidence and no failing validation.
 */
class AssuranceOutcome extends Page
{
    use UsesDashboardHero;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'assurance-outcome';

    protected string $view = 'filament.pages.assurance-outcome';

    public ?CanonicalControl $outcome = null;

    /** @var array<string, mixed> */
    public array $coverage = [];

    /** @var array<int, array<string, mixed>> */
    public array $controlRows = [];

    /** @var array<int, array<string, mixed>> */
    public array $evidenceRows = [];

    /** @var array<int, array<string, mixed>> */
    public array $findingRows = [];

    /** @var array<int, string> */
    public array $ownerNames = [];

    /** @var array<int, string> */
    public array $frameworkCodes = [];

    public string $outcomeStatus = 'no_control';

    public int $coveragePercent = 0;

    public int $coveredControls = 0;

    public int $totalControls = 0;

    public int $riskCount = 0;

    public int $assetCount = 0;

    public function mount(): void
    {
        $code = trim((string) request()->query('code', ''));

        $this->outcome = CanonicalControl::query()->where('code', $code)->first();

        abort_if($this->outcome === null, 404);

        $this->loadCard();
    }

    public function getTitle(): string
    {
        return $this->outcome?->name ?? __('assurance.outcome.title');
    }

    public function getBreadcrumbs(): array
    {
        return [
            FrameworkMatrix::getUrl() => FrameworkMatrix::getNavigationLabel(),
            $this->outcome?->code ?? '',
        ];
    }

    public function statusColor(): string
    {
        return match ($this->outcomeStatus) {
            'covered' => 'success',
            'partial', 'evidence_stale' => 'warning',
            'validation_failing' => 'danger',
            default => 'gray',
        };
    }

    private function loadCard(): void
    {
        $outcome = $this->outcome;

        $this->coverage = collect(app(CanonicalOutcomeCoverage::class)->summary())
            ->firstWhere('code', $outcome->code) ?? [];

        /** @var Collection<int, Control> $controls */
        $controls = $outcome->controls()
            ->with('standard:id,code,name')
            ->orderBy('controls.code')
            ->get();

        $ids = $controls->pluck('id')->all();

        $evidence = EvidenceRecord::query()
            ->whereIn('control_id', $ids)
            ->selectRaw('control_id, count(*) as total, max(collected_at) as latest')
            ->groupBy('control_id')
            ->get()
            ->keyBy('control_id');

        $validations = ControlValidation::query()
            ->whereIn('control_id', $ids)
            ->orderByDesc('evaluated_at')
            ->orderByDesc('id')
            ->get()
            ->unique('control_id')
            ->keyBy('control_id');

        $expectedDays = isset($this->coverage['expected_interval_days'])
            ? (int) $this->coverage['expected_interval_days']
            : null;

        $this->controlRows = $controls->map(function ($control) use ($evidence, $validations, $expectedDays): array {
            $row = $evidence->get($control->getKey());
            $validation = $validations->get($control->getKey());
            $count = (int) ($row->total ?? 0);
            $latest = $row->latest ?? null;

            $status = match (true) {
                $validation !== null && $validation->status === ControlStatus::Failed => 'validation_failing',
                $count > 0 => 'covered',
                default => 'no_evidence',
            };

            // Freshness is part of the status. A record that exists but is older
            // than the outcome's expected interval is not a green result.
            if ($status === 'covered' && $expectedDays !== null && $latest !== null) {
                $staleAt = CarbonImmutable::parse($latest)->addDays($expectedDays);

                if ($staleAt->lt(CarbonImmutable::now())) {
                    $status = 'evidence_stale';
                }
            }

            return [
                'id' => $control->getKey(),
                'code' => (string) $control->code,
                'title' => (string) $control->title,
                'standard_code' => (string) ($control->standard?->code ?? ''),
                'standard_name' => (string) ($control->standard?->name ?? ''),
                'status' => $status,
                'evidence_count' => $count,
                'latest_evidence_at' => $latest,
            ];
        })->values()->all();

        $this->totalControls = count($this->controlRows);
        $this->coveredControls = count(array_filter(
            $this->controlRows,
            fn (array $row): bool => $row['status'] === 'covered',
        ));

        $this->coveragePercent = $this->totalControls === 0
            ? 0
            : (int) round(($this->coveredControls / $this->totalControls) * 100);

        $this->outcomeStatus = match (true) {
            $this->totalControls === 0 => 'no_control',
            in_array('validation_failing', array_column($this->controlRows, 'status'), true) => 'validation_failing',
            in_array('evidence_stale', array_column($this->controlRows, 'status'), true) => 'evidence_stale',
            $this->coveredControls === $this->totalControls => 'covered',
            $this->coveredControls === 0 => 'no_evidence',
            default => 'partial',
        };

        $this->frameworkCodes = $controls
            ->pluck('standard.code')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $this->evidenceRows = EvidenceRecord::query()
            ->with('source:id,name')
            ->whereIn('control_id', $ids)
            ->orderByDesc('collected_at')
            ->limit(10)
            ->get()
            ->map(fn (EvidenceRecord $record): array => [
                'control_code' => (string) ($controls->firstWhere('id', $record->control_id)?->code ?? ''),
                'external_id' => (string) $record->external_id,
                'evidence_type' => EvidenceTypeLabel::label($record->evidence_type),
                'status' => $record->status->value,
                'collected_at' => $record->collected_at?->toDateTimeString() ?? '',
                'source' => (string) ($record->source?->name ?? ''),
                'hash' => substr((string) $record->payload_sha256, 0, 12),
            ])
            ->all();

        $this->findingRows = Finding::query()
            ->with('owner:id,name')
            ->whereIn('control_id', $ids)
            ->where('status', FindingStatus::Open)
            ->orderByDesc('severity')
            ->limit(10)
            ->get()
            ->map(fn (Finding $finding): array => [
                'title' => (string) $finding->title,
                'severity' => $finding->severity->value,
                'owner' => (string) ($finding->owner?->getAttribute('name') ?? ''),
                'due_at' => $finding->due_at?->toDateString() ?? '',
            ])
            ->all();

        $this->ownerNames = Implementation::query()
            ->with('implementationOwner:id,name')
            ->whereHas('controls', fn ($query) => $query->whereIn('controls.id', $ids))
            ->get()
            ->pluck('implementationOwner.name')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $this->riskCount = Risk::query()
            ->whereHas('implementations', fn ($query) => $query->whereHas(
                'controls',
                fn ($controls) => $controls->whereIn('controls.id', $ids),
            ))
            ->count();

        $this->assetCount = EvidenceRecord::query()
            ->whereIn('control_id', $ids)
            ->whereNotNull('asset_id')
            ->distinct()
            ->count('asset_id');
    }

    public function controlUrl(int $id): string
    {
        return ControlResource::getUrl('view', ['record' => $id], panel: 'app');
    }

    public function findingsUrl(): string
    {
        return FindingResource::getUrl('index', panel: 'app');
    }

    public function matrixUrl(): string
    {
        return FrameworkMatrix::getUrl();
    }
}
