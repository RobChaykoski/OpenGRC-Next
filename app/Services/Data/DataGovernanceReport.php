<?php

namespace App\Services\Data;

use App\Models\DataAsset;
use App\Models\EvidenceRecord;
use Carbon\CarbonInterface;

/**
 * Snapshot of data-governance posture for the report page and PDF.
 *
 * Reads only aggregate evidence and register counts. It never selects database
 * rows, DLP matched values, credentials or secrets.
 */
final class DataGovernanceReport
{
    public function __construct(
        private readonly SqlComplianceReview $sqlCompliance,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $catalog = $this->catalog();
        $sql = $this->sqlCompliance->overview();
        $assets = $this->assets();
        $trends = $this->trends();

        return [
            'generated_at' => now(),
            'catalog' => $catalog,
            'sql' => $sql,
            'assets' => $assets,
            'trends' => $trends,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function catalog(): array
    {
        $ids = EvidenceRecord::query()
            ->selectRaw('max(id)')
            ->where('evidence_type', 'catalog-governance')
            ->groupBy('external_id');

        $records = EvidenceRecord::query()
            ->whereIn('id', $ids)
            ->orderByDesc('collected_at')
            ->get();

        $inventory = EvidenceRecord::query()
            ->where('evidence_type', 'catalog-inventory')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();

        $inventoryPayload = is_array($inventory?->payload) ? $inventory->payload : [];
        $counts = is_array($inventoryPayload['counts'] ?? null) ? $inventoryPayload['counts'] : [];
        $quality = is_array($inventoryPayload['dataQuality'] ?? null) ? $inventoryPayload['dataQuality'] : [];

        $tables = 0;
        $owned = 0;
        $classified = 0;
        $sensitive = 0;
        $columns = 0;
        $topTags = [];
        $mapped = [];
        $lastCollected = $inventory?->collected_at;
        $services = [];

        foreach ($records as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];
            $service = is_array($payload['service'] ?? null) ? $payload['service'] : [];
            $tableCount = (int) ($payload['tableCount'] ?? 0);

            if (($payload['reason'] ?? null) === 'no_tables') {
                continue;
            }

            $tables += $tableCount;
            $columns += (int) ($payload['columnCount'] ?? 0);
            $owned += (int) ($payload['ownedTableCount'] ?? 0);
            $classified += (int) ($payload['classifiedTableCount'] ?? 0);
            $sensitive += (int) ($payload['sensitiveTableCount'] ?? 0);

            foreach ((array) ($payload['classificationTags'] ?? []) as $tag => $count) {
                if (is_string($tag) && is_numeric($count)) {
                    $topTags[$tag] = ($topTags[$tag] ?? 0) + (int) $count;
                }
            }

            foreach ((array) ($payload['mappedClassifications'] ?? []) as $code => $count) {
                if (is_string($code) && is_numeric($count)) {
                    $mapped[$code] = ($mapped[$code] ?? 0) + (int) $count;
                }
            }

            $services[] = [
                'name' => (string) ($service['name'] ?? $record->external_id),
                'type' => (string) ($service['type'] ?? '—'),
                'tables' => $tableCount,
                'columns' => (int) ($payload['columnCount'] ?? 0),
                'owned_percent' => $tableCount > 0
                    ? round((int) ($payload['ownedTableCount'] ?? 0) / $tableCount * 100, 1)
                    : null,
                'classified_percent' => $tableCount > 0
                    ? round((int) ($payload['classifiedTableCount'] ?? 0) / $tableCount * 100, 1)
                    : null,
                'status' => $record->status?->getLabel() ?? 'Unknown',
            ];

            if ($record->collected_at instanceof CarbonInterface
                && ($lastCollected === null || $record->collected_at->gt($lastCollected))) {
                $lastCollected = $record->collected_at;
            }
        }

        arsort($topTags);
        arsort($mapped);

        return [
            'configured' => $records->isNotEmpty() || $inventory !== null,
            'databases' => (int) ($counts['databases'] ?? 0),
            'schemas' => (int) ($counts['schemas'] ?? 0),
            'tables' => $tables > 0 ? $tables : (int) ($counts['tables'] ?? 0),
            'columns' => $columns > 0 ? $columns : (int) ($counts['columns'] ?? 0),
            'owned' => $owned,
            'classified' => $classified,
            'sensitive' => $sensitive,
            'owner_percent' => $tables > 0 ? round($owned / $tables * 100, 1) : null,
            'classified_percent' => $tables > 0 ? round($classified / $tables * 100, 1) : null,
            'sensitive_percent' => $tables > 0 ? round($sensitive / $tables * 100, 1) : null,
            'test_cases' => (int) ($counts['testCases'] ?? $quality['total'] ?? 0),
            'quality_failed' => (int) ($quality['failed'] ?? 0),
            'quality_pass_rate' => $quality['passRate'] ?? null,
            'top_tags' => array_slice($topTags, 0, 8, true),
            'mapped_classifications' => $mapped,
            'last_collected' => $lastCollected,
            'services' => collect($services)->sortBy('name')->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function assets(): array
    {
        $assets = DataAsset::query()->get([
            'id',
            'code',
            'owner_id',
            'classification_id',
            'classification_status',
            'business_criticality',
            'regulatory_regimes',
            'is_active',
        ]);

        $total = $assets->count();
        $om = $assets->filter(fn (DataAsset $asset): bool => str_starts_with((string) $asset->code, 'OM-'))->count();
        $sql = $assets->filter(fn (DataAsset $asset): bool => str_starts_with((string) $asset->code, 'SQL-'))->count();
        $manual = max(0, $total - $om - $sql);
        $owned = $assets->whereNotNull('owner_id')->count();
        $classified = $assets->whereNotNull('classification_id')->count();
        $suggested = $assets->where('classification_status', DataAsset::CLASSIFICATION_SUGGESTED)->count();
        $confirmed = $assets->where('classification_status', DataAsset::CLASSIFICATION_CONFIRMED)->count();
        $criticality = $assets->whereNotNull('business_criticality')->count();
        $regimes = $assets->filter(fn (DataAsset $asset): bool => is_array($asset->regulatory_regimes) && $asset->regulatory_regimes !== [])->count();

        return [
            'total' => $total,
            'active' => $assets->where('is_active', true)->count(),
            'catalog_tables' => $om,
            'sql_databases' => $sql,
            'manual' => $manual,
            'owned' => $owned,
            'unowned' => $total - $owned,
            'classified' => $classified,
            'classification_suggested' => $suggested,
            'classification_confirmed' => $confirmed,
            'unclassified' => $total - $classified,
            'with_criticality' => $criticality,
            'missing_criticality' => $total - $criticality,
            'with_regimes' => $regimes,
            'missing_regimes' => $total - $regimes,
        ];
    }

    /**
     * Aggregate trend from the append-only catalog governance evidence. Each
     * point is the cumulative latest payload per service at that date.
     *
     * @return list<array{date: string, tables: int, owned_percent: float|null, classified_percent: float|null, sensitive: int}>
     */
    public function trends(): array
    {
        $records = EvidenceRecord::query()
            ->where('evidence_type', 'catalog-governance')
            ->orderBy('collected_at')
            ->orderBy('id')
            ->get(['external_id', 'collected_at', 'payload']);

        $latest = [];
        $snapshots = [];
        $currentDate = null;

        foreach ($records as $record) {
            $date = $record->collected_at?->toDateString();

            if (! is_string($date) || $date === '') {
                continue;
            }

            if ($currentDate !== null && $date !== $currentDate) {
                $snapshots[] = $this->snapshot($currentDate, $latest);
            }

            $latest[(string) $record->external_id] = is_array($record->payload) ? $record->payload : [];
            $currentDate = $date;
        }

        if ($currentDate !== null) {
            $snapshots[] = $this->snapshot($currentDate, $latest);
        }

        return array_slice($snapshots, -14);
    }

    /**
     * @param  array<string, array<string, mixed>>  $latest
     * @return array{date: string, tables: int, owned_percent: float|null, classified_percent: float|null, sensitive: int}
     */
    private function snapshot(string $date, array $latest): array
    {
        $tables = 0;
        $owned = 0;
        $classified = 0;
        $sensitive = 0;

        foreach ($latest as $payload) {
            if (($payload['reason'] ?? null) === 'no_tables') {
                continue;
            }

            $tables += (int) ($payload['tableCount'] ?? 0);
            $owned += (int) ($payload['ownedTableCount'] ?? 0);
            $classified += (int) ($payload['classifiedTableCount'] ?? 0);
            $sensitive += (int) ($payload['sensitiveTableCount'] ?? 0);
        }

        return [
            'date' => $date,
            'tables' => $tables,
            'owned_percent' => $tables > 0 ? round($owned / $tables * 100, 1) : null,
            'classified_percent' => $tables > 0 ? round($classified / $tables * 100, 1) : null,
            'sensitive' => $sensitive,
        ];
    }
}
