<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\DataGovernanceReport;
use App\Models\EvidenceRecord;
use App\Services\Data\DataGovernanceReport as DataGovernanceReportService;
use Carbon\CarbonInterface;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Collection;

/**
 * Catalog ownership and classification coverage from OpenMetadata evidence.
 *
 * The widget reads the latest aggregate per catalog service. It never renders a
 * table name, column, sample or row; the payload only carries counts.
 */
class CatalogGovernanceWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 8;

    protected function getStats(): array
    {
        $records = $this->latestRecords();
        $inventory = $this->latestInventoryRecord();
        $inventoryPayload = $inventory !== null && is_array($inventory->payload) ? $inventory->payload : [];
        $counts = is_array($inventoryPayload['counts'] ?? null) ? $inventoryPayload['counts'] : [];
        $inventoryServices = is_array($inventoryPayload['services'] ?? null) ? count($inventoryPayload['services']) : 0;
        $quality = is_array($inventoryPayload['dataQuality'] ?? null) ? $inventoryPayload['dataQuality'] : [];
        $qualityTotal = (int) ($quality['total'] ?? $counts['testCases'] ?? 0);
        $qualityFailed = (int) ($quality['failed'] ?? 0);
        $qualityPassRate = $quality['passRate'] ?? null;

        if ($records->isEmpty() && $inventory === null) {
            return [
                Stat::make(__('dspm.catalog.heading'), '—')
                    ->description(__('dspm.catalog.not_configured'))
                    ->descriptionIcon('heroicon-m-circle-stack')
                    ->color('gray'),
            ];
        }

        $tables = 0;
        $owned = 0;
        $classified = 0;
        $lastCollected = null;
        $hasGovernance = $records->isNotEmpty();

        foreach ($records as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];

            $tables += (int) ($payload['tableCount'] ?? 0);
            $owned += (int) ($payload['ownedTableCount'] ?? 0);
            $classified += (int) ($payload['classifiedTableCount'] ?? 0);

            $collectedAt = $record->collected_at;

            if ($collectedAt instanceof CarbonInterface
                && ($lastCollected === null || $collectedAt->gt($lastCollected))) {
                $lastCollected = $collectedAt;
            }
        }

        $serviceCount = $records->count();
        $databases = (int) ($counts['databases'] ?? 0);
        $schemas = (int) ($counts['schemas'] ?? 0);
        $columns = (int) ($counts['columns'] ?? 0);
        $inventoryTables = (int) ($counts['tables'] ?? 0);

        if ($serviceCount === 0) {
            $serviceCount = (int) ($counts['databaseServices'] ?? 0);
            if ($serviceCount === 0) {
                $serviceCount = $inventoryServices;
            }
        }

        if ($tables === 0) {
            $tables = $inventoryTables;
        }

        $inventoryCollectedAt = $inventory?->collected_at;
        if ($inventoryCollectedAt instanceof CarbonInterface
            && ($lastCollected === null || $inventoryCollectedAt->gt($lastCollected))) {
            $lastCollected = $inventoryCollectedAt;
        }

        $ownerPercent = $hasGovernance && $tables > 0 ? round($owned / $tables * 100, 1) : null;
        $classifiedPercent = $hasGovernance && $tables > 0 ? round($classified / $tables * 100, 1) : null;
        $hasInventoryDetail = $databases > 0 || $schemas > 0 || $columns > 0;
        $staleAfter = max(1, (int) config('openmetadata.stale_after_days', 7));

        $coverageColor = fn (?float $value): string => match (true) {
            $value === null => 'gray',
            $value >= 90 => 'success',
            $value >= 50 => 'warning',
            default => 'danger',
        };

        $freshnessColor = match (true) {
            $lastCollected === null => 'gray',
            $lastCollected->gte(now()->subDays($staleAfter)) => 'success',
            $lastCollected->gte(now()->subDays($staleAfter * 2)) => 'warning',
            default => 'danger',
        };

        $trends = app(DataGovernanceReportService::class)->trends();
        $ownerTrend = array_values(array_filter(array_map(
            fn (array $point): mixed => $point['owned_percent'] ?? null,
            $trends,
        ), 'is_numeric'));
        $classifiedTrend = array_values(array_filter(array_map(
            fn (array $point): mixed => $point['classified_percent'] ?? null,
            $trends,
        ), 'is_numeric'));

        $ownerStat = Stat::make(
            __('dspm.catalog.owners'),
            $ownerPercent === null ? '—' : $ownerPercent.'%'
        )
            ->description($ownerPercent === null
                ? __('dspm.catalog.coverage_unknown')
                : __('dspm.catalog.owners_detail', [
                    'owned' => number_format($owned),
                    'total' => number_format($tables),
                ]))
            ->descriptionIcon('heroicon-m-user-circle')
            ->color($coverageColor($ownerPercent));

        if (count($ownerTrend) >= 2) {
            $ownerStat->chart($ownerTrend);
        }

        $classifiedStat = Stat::make(
            __('dspm.catalog.classification'),
            $classifiedPercent === null ? '—' : $classifiedPercent.'%'
        )
            ->description($classifiedPercent === null
                ? __('dspm.catalog.coverage_unknown')
                : __('dspm.catalog.classification_detail', [
                    'classified' => number_format($classified),
                    'total' => number_format($tables),
                ]))
            ->descriptionIcon('heroicon-m-tag')
            ->color($coverageColor($classifiedPercent));

        if (count($classifiedTrend) >= 2) {
            $classifiedStat->chart($classifiedTrend);
        }

        return [
            Stat::make(__('dspm.catalog.services'), $serviceCount)
                ->description($hasInventoryDetail
                    ? __('dspm.catalog.inventory_detail', [
                        'databases' => number_format($databases),
                        'schemas' => number_format($schemas),
                        'tables' => number_format($tables),
                        'columns' => number_format($columns),
                    ])
                    : __('dspm.catalog.services_detail', ['tables' => number_format($tables)]))
                ->descriptionIcon('heroicon-m-circle-stack')
                ->color('gray'),

            $ownerStat,
            $classifiedStat,

            Stat::make(
                __('dspm.catalog.freshness'),
                $lastCollected?->diffForHumans() ?? __('dspm.catalog.never')
            )
                ->description($lastCollected === null
                    ? __('dspm.catalog.not_configured')
                    : __('dspm.catalog.last_collected', ['date' => $lastCollected->toDayDateTimeString()]))
                ->descriptionIcon('heroicon-m-clock')
                ->color($freshnessColor),

            Stat::make(
                __('dspm.catalog.quality'),
                $qualityTotal > 0 && $qualityPassRate !== null ? $qualityPassRate.'%' : '—'
            )
                ->description($qualityTotal > 0
                    ? __('dspm.catalog.quality_detail', [
                        'tests' => number_format($qualityTotal),
                        'failed' => number_format($qualityFailed),
                    ])
                    : __('dspm.catalog.quality_unknown'))
                ->descriptionIcon('heroicon-m-check-badge')
                ->color($qualityTotal === 0 ? 'gray' : ($qualityFailed > 0 ? 'warning' : 'success'))
                ->url(DataGovernanceReport::getUrl()),
        ];
    }

    /**
     * The latest aggregate record per catalog service.
     *
     * @return Collection<int, EvidenceRecord>
     */
    protected function latestRecords(): Collection
    {
        $ids = EvidenceRecord::query()
            ->selectRaw('max(id)')
            ->where('evidence_type', 'catalog-governance')
            ->groupBy('external_id');

        return EvidenceRecord::query()->whereIn('id', $ids)->get();
    }

    /**
     * The latest consolidated catalog inventory record, used for the wider
     * entity counts and freshness shown alongside governance coverage.
     */
    protected function latestInventoryRecord(): ?EvidenceRecord
    {
        return EvidenceRecord::query()
            ->where('evidence_type', 'catalog-inventory')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();
    }
}
