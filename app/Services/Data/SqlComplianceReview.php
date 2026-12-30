<?php

namespace App\Services\Data;

use App\Enums\DataExposure;
use App\Filament\Resources\DataAssetResource;
use App\Models\DataAsset;
use App\Models\DataCatalogReview;
use App\Models\DataClassification;
use App\Models\EvidenceRecord;
use App\Models\User;
use App\Services\Evidence\Connectors\OpenMetadataConnector;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Read-only SQL compliance review built on OpenMetadata database metadata.
 *
 * OpenGRC never connects to the database or stores SQL credentials. The review
 * page only presents database-level counts and tag-derived suggestions; a
 * person accepts or dismisses each suggestion, and acceptance creates or links
 * a DataAsset in the compliance register.
 */
final class SqlComplianceReview
{
    public function __construct(
        private readonly SqlComplianceAdvisor $advisor,
    ) {}

    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     summary: array<string, mixed>
     * }
     */
    public function overview(): array
    {
        $rows = $this->loadRows();

        $tables = 0;
        $owned = 0;
        $classified = 0;
        $sensitive = 0;
        $lastCollected = null;
        $pending = 0;
        $accepted = 0;
        $dismissed = 0;
        $stale = 0;

        foreach ($rows as $row) {
            $tables += $row['tables'];
            $owned += $row['owned'];
            $classified += $row['classified'];
            $sensitive += $row['sensitive'];

            if ($row['stale']) {
                $stale++;
            }

            match ($row['status']) {
                'accepted' => $accepted++,
                'dismissed' => $dismissed++,
                default => $pending++,
            };

            if ($row['collected_at'] instanceof CarbonInterface
                && ($lastCollected === null || $row['collected_at']->gt($lastCollected))) {
                $lastCollected = $row['collected_at'];
            }
        }

        return [
            'rows' => $rows,
            'summary' => [
                'databases' => count($rows),
                'pending' => $pending,
                'accepted' => $accepted,
                'dismissed' => $dismissed,
                'stale' => $stale,
                'tables' => $tables,
                'owned' => $owned,
                'classified' => $classified,
                'sensitive' => $sensitive,
                'owner_percent' => $tables > 0 ? round($owned / $tables * 100, 1) : null,
                'classified_percent' => $tables > 0 ? round($classified / $tables * 100, 1) : null,
                'sensitive_percent' => $tables > 0 ? round($sensitive / $tables * 100, 1) : null,
                'last_collected' => $lastCollected,
                'stale_after_days' => max(1, (int) config('openmetadata.stale_after_days', 7)),
            ],
        ];
    }

    /**
     * Accept one catalog suggestion and create or link its data asset.
     *
     * @return array{asset: DataAsset, created: bool}
     */
    public function accept(string $key, User $reviewer): array
    {
        $rows = $this->loadRows();
        $row = $this->findRow($rows, $key);

        if ($row === null) {
            throw new InvalidArgumentException(__('sql_compliance.errors.not_found'));
        }

        if ($row['status'] === 'accepted' && $row['data_asset_id'] !== null) {
            $asset = DataAsset::query()->find($row['data_asset_id']);

            if ($asset instanceof DataAsset) {
                return ['asset' => $asset, 'created' => false];
            }
        }

        return DB::transaction(function () use ($row, $reviewer): array {
            /** @var array<string, mixed> $suggestion */
            $suggestion = $row['suggestion'];
            $code = $this->assetCode($row['service'], $row['database']);
            $asset = DataAsset::withTrashed()->where('code', $code)->first();
            $created = false;

            if (! $asset instanceof DataAsset) {
                $asset = DataAsset::create([
                    'code' => $code,
                    'name' => $row['database'].' · '.$row['service'],
                    'description' => __('sql_compliance.asset_description', [
                        'service' => $row['service'],
                        'database' => $row['database'],
                        'schemas' => $row['schemas'],
                        'tables' => $row['tables'],
                        'columns' => $row['columns'],
                    ]),
                    'owner_id' => $row['suggested_owner_id'] ?? null,
                    'asset_id' => null,
                    'application_id' => null,
                    'classification_id' => $suggestion['classification_id'] ?? null,
                    'classification_source' => 'sql_compliance_review',
                    'classification_status' => DataAsset::CLASSIFICATION_CONFIRMED,
                    'classification_reviewed_at' => now(),
                    'classification_reviewed_by' => $reviewer->getKey(),
                    'sensitivity' => $suggestion['sensitivity'] ?? null,
                    'record_count' => null,
                    'data_types' => $suggestion['data_types'] ?? [],
                    'exposure' => DataExposure::UNKNOWN->value,
                    'jurisdictions' => null,
                    'regulatory_regimes' => null,
                    'business_criticality' => null,
                    'is_active' => true,
                    'last_reviewed_at' => today()->toDateString(),
                    'created_by' => $reviewer->getKey(),
                ]);
                $created = true;
            } elseif ($asset->trashed()) {
                $asset->restore();
                $asset->fill([
                    'classification_id' => $suggestion['classification_id'] ?? null,
                    'classification_source' => 'sql_compliance_review',
                    'classification_status' => DataAsset::CLASSIFICATION_CONFIRMED,
                    'classification_reviewed_at' => now(),
                    'classification_reviewed_by' => $reviewer->getKey(),
                    'sensitivity' => $suggestion['sensitivity'] ?? null,
                    'data_types' => $suggestion['data_types'] ?? [],
                    'last_reviewed_at' => today()->toDateString(),
                ])->save();
                $created = true;
            }

            DataCatalogReview::query()->updateOrCreate(
                [
                    'source' => DataCatalogReview::SOURCE_OPENMETADATA,
                    'external_key' => $row['key'],
                ],
                [
                    'service_name' => $row['service'],
                    'database_name' => $row['database'],
                    'status' => DataCatalogReview::STATUS_ACCEPTED,
                    'data_asset_id' => $asset->getKey(),
                    'reviewer_id' => $reviewer->getKey(),
                    'suggestion' => $this->snapshot($suggestion),
                    'reviewed_at' => now(),
                ]
            );

            return ['asset' => $asset, 'created' => $created];
        });
    }

    /**
     * Accept several selected databases in one reviewer action.
     *
     * @param  array<int, mixed>  $keys
     * @return array{accepted: int, skipped: int}
     */
    public function acceptMany(array $keys, User $reviewer): array
    {
        $rows = $this->loadRows();
        $accepted = 0;
        $skipped = 0;
        $unique = [];

        foreach ($keys as $key) {
            if (is_string($key) && $key !== '') {
                $unique[$key] = true;
            }
        }

        DB::transaction(function () use ($unique, $rows, $reviewer, &$accepted, &$skipped): void {
            foreach (array_keys($unique) as $key) {
                $row = $this->findRow($rows, $key);

                if ($row === null) {
                    $skipped++;

                    continue;
                }

                $this->accept($key, $reviewer);
                $accepted++;
            }
        });

        return ['accepted' => $accepted, 'skipped' => $skipped];
    }

    public function dismiss(string $key, User $reviewer): void
    {
        $rows = $this->loadRows();
        $row = $this->findRow($rows, $key);

        if ($row === null) {
            throw new InvalidArgumentException(__('sql_compliance.errors.not_found'));
        }

        if ($row['status'] === 'accepted') {
            throw new InvalidArgumentException(__('sql_compliance.errors.already_accepted'));
        }

        DataCatalogReview::query()->updateOrCreate(
            [
                'source' => DataCatalogReview::SOURCE_OPENMETADATA,
                'external_key' => $row['key'],
            ],
            [
                'service_name' => $row['service'],
                'database_name' => $row['database'],
                'status' => DataCatalogReview::STATUS_DISMISSED,
                'data_asset_id' => null,
                'reviewer_id' => $reviewer->getKey(),
                'suggestion' => $this->snapshot($row['suggestion']),
                'reviewed_at' => now(),
            ]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRows(): array
    {
        $ids = EvidenceRecord::query()
            ->selectRaw('max(id)')
            ->where('evidence_type', OpenMetadataConnector::DATABASE_EVIDENCE_TYPE)
            ->groupBy('external_id');

        $records = EvidenceRecord::query()
            ->whereIn('id', $ids)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get();

        $decisions = DataCatalogReview::query()
            ->where('source', DataCatalogReview::SOURCE_OPENMETADATA)
            ->with(['dataAsset', 'reviewer'])
            ->get()
            ->keyBy('external_key');

        /** @var Collection<string, DataClassification> $classifications */
        $classifications = DataClassification::query()
            ->get()
            ->keyBy('code');

        $users = User::query()->get(['id', 'name', 'email']);
        $staleDays = max(1, (int) config('openmetadata.stale_after_days', 7));
        $rows = [];

        foreach ($records as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];
            $service = is_array($payload['service'] ?? null)
                ? (string) ($payload['service']['name'] ?? '')
                : '';
            $database = is_array($payload['database'] ?? null)
                ? (string) ($payload['database']['name'] ?? '')
                : '';

            if ($service === '' || $database === '') {
                continue;
            }

            $rows[] = $this->buildRow(
                key: (string) $record->external_id,
                service: $service,
                database: $database,
                payload: $payload,
                collectedAt: $record->collected_at,
                staleDays: $staleDays,
                decision: $decisions->get($record->external_id),
                classifications: $classifications,
                users: $users,
            );
        }

        if ($rows === []) {
            $inventory = EvidenceRecord::query()
                ->where('evidence_type', OpenMetadataConnector::INVENTORY_EVIDENCE_TYPE)
                ->orderByDesc('collected_at')
                ->orderByDesc('id')
                ->first();

            $inventoryPayload = is_array($inventory?->payload) ? $inventory->payload : [];
            $databases = is_array($inventoryPayload['databases'] ?? null) ? $inventoryPayload['databases'] : [];

            foreach ($databases as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $service = is_string($entry['service'] ?? null) ? trim($entry['service']) : '';
                $database = is_string($entry['name'] ?? null) ? trim($entry['name']) : '';

                if ($service === '' || $database === '') {
                    continue;
                }

                $rows[] = $this->buildRow(
                    key: 'openmetadata:database:'.$service.'.'.$database,
                    service: $service,
                    database: $database,
                    payload: [],
                    collectedAt: $inventory?->collected_at,
                    staleDays: $staleDays,
                    decision: $decisions->get('openmetadata:database:'.$service.'.'.$database),
                    classifications: $classifications,
                    users: $users,
                );
            }
        }

        usort($rows, function (array $a, array $b): int {
            $order = ['pending' => 0, 'accepted' => 1, 'dismissed' => 2];

            return [$order[$a['status']] ?? 3, strtolower($a['service']), strtolower($a['database'])]
                <=> [$order[$b['status']] ?? 3, strtolower($b['service']), strtolower($b['database'])];
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  Collection<string, DataClassification>  $classifications
     * @param  Collection<int, User>  $users
     * @return array<string, mixed>
     */
    private function buildRow(
        string $key,
        string $service,
        string $database,
        array $payload,
        mixed $collectedAt,
        int $staleDays,
        ?DataCatalogReview $decision,
        Collection $classifications,
        Collection $users,
    ): array {
        $tables = (int) ($payload['tableCount'] ?? 0);
        $columns = (int) ($payload['columnCount'] ?? 0);
        $owned = (int) ($payload['ownedTableCount'] ?? 0);
        $classified = (int) ($payload['classifiedTableCount'] ?? 0);
        $sensitive = (int) ($payload['sensitiveTableCount'] ?? 0);
        $schemas = (int) ($payload['schemaCount'] ?? 0);
        $tags = is_array($payload['classificationTags'] ?? null) ? $payload['classificationTags'] : [];
        $mapped = is_array($payload['mappedClassifications'] ?? null) ? $payload['mappedClassifications'] : [];
        $catalogOwners = array_values(array_filter(
            is_array($payload['owners'] ?? null) ? $payload['owners'] : [],
            fn (mixed $owner): bool => is_string($owner) && trim($owner) !== '',
        ));
        $ownerKeys = array_values(array_filter(
            is_array($payload['ownerKeys'] ?? null) ? $payload['ownerKeys'] : [],
            fn (mixed $owner): bool => is_string($owner) && trim($owner) !== '',
        ));
        $suggestedOwner = $this->matchOwner($ownerKeys !== [] ? $ownerKeys : $catalogOwners, $users);
        $collected = $collectedAt instanceof CarbonInterface ? $collectedAt : null;

        $status = 'pending';
        $assetId = null;
        $assetUrl = null;
        $reviewedBy = null;
        $reviewedAt = null;

        if ($decision instanceof DataCatalogReview) {
            if ($decision->status === DataCatalogReview::STATUS_DISMISSED) {
                $status = 'dismissed';
                $reviewedBy = $decision->reviewer?->name;
                $reviewedAt = $decision->reviewed_at;
            } elseif ($decision->status === DataCatalogReview::STATUS_ACCEPTED && $decision->dataAsset !== null) {
                $status = 'accepted';
                $assetId = (int) $decision->dataAsset->getKey();
                $assetUrl = DataAssetResource::getUrl('view', ['record' => $decision->dataAsset]);
                $reviewedBy = $decision->reviewer?->name;
                $reviewedAt = $decision->reviewed_at;
            }
        }

        $suggestion = $this->advisor->suggest($payload, $classifications);
        $updatedSinceReview = $decision !== null
            && $decision->reviewed_at !== null
            && $collected !== null
            && $collected->gt($decision->reviewed_at);

        return [
            'key' => $key,
            'service' => $service,
            'database' => $database,
            'schemas' => $schemas,
            'tables' => $tables,
            'columns' => $columns,
            'owned' => $owned,
            'classified' => $classified,
            'sensitive' => $sensitive,
            'owner_percent' => $tables > 0 ? round($owned / $tables * 100, 1) : null,
            'classified_percent' => $tables > 0 ? round($classified / $tables * 100, 1) : null,
            'sensitive_percent' => $tables > 0 ? round($sensitive / $tables * 100, 1) : null,
            'classification_tags' => $tags,
            'mapped_classifications' => $mapped,
            'collected_at' => $collected,
            'stale' => $collected === null || $collected->lt(now()->subDays($staleDays)),
            'status' => $status,
            'reviewed_by' => $reviewedBy,
            'reviewed_at' => $reviewedAt,
            'data_asset_id' => $assetId,
            'data_asset_url' => $assetUrl,
            'catalog_updated_since_review' => $updatedSinceReview,
            'catalog_owners' => $catalogOwners,
            'suggested_owner_id' => $suggestedOwner?->getKey(),
            'suggested_owner_name' => $suggestedOwner?->name,
            'suggestion' => $suggestion,
        ];
    }

    /**
     * Match an OpenMetadata owner name, email or email local part to an
     * unambiguous OpenGRC user. No fuzzy guesses: an unmatched owner stays for
     * the reviewer to assign.
     *
     * @param  array<int, string>  $catalogOwners
     * @param  Collection<int, User>  $users
     */
    private function matchOwner(array $catalogOwners, Collection $users): ?User
    {
        if ($catalogOwners === []) {
            return null;
        }

        $matches = [];

        foreach ($users as $user) {
            $keys = array_filter([
                strtolower(trim((string) $user->name)),
                strtolower(trim((string) $user->email)),
                (string) strtolower(trim((string) strtok((string) $user->email, '@'))),
            ]);

            foreach ($catalogOwners as $owner) {
                $normalized = strtolower(trim($owner));

                if ($normalized !== '' && in_array($normalized, $keys, true)) {
                    $matches[$user->getKey()] = $user;
                }
            }
        }

        if (count($matches) !== 1) {
            return null;
        }

        $match = reset($matches);

        return $match instanceof User ? $match : null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function findRow(array $rows, string $key): ?array
    {
        foreach ($rows as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $suggestion
     * @return array<string, mixed>
     */
    private function snapshot(array $suggestion): array
    {
        return [
            'classification_code' => $suggestion['classification_code'] ?? null,
            'classification_label' => $suggestion['classification_label'] ?? null,
            'sensitivity' => $suggestion['sensitivity'] ?? null,
            'data_types' => $suggestion['data_types'] ?? [],
            'rationale' => $suggestion['rationale'] ?? [],
            'confidence' => $suggestion['confidence'] ?? 'none',
        ];
    }

    private function assetCode(string $service, string $database): string
    {
        $slug = trim(substr(Str::upper(Str::slug($service.'-'.$database, '-')), 0, 19), '-');
        $slug = $slug !== '' ? $slug : 'SQL';
        $hash = substr(hash('sha256', $service."\0".$database), 0, 8);

        return 'SQL-'.$slug.'-'.$hash;
    }
}
