<?php

namespace App\Services\ControlPlane;

use App\Enums\ApplicationStatus;
use App\Enums\EvidenceSourceType;
use App\Filament\Admin\Resources\EvidenceSourceResource;
use App\Filament\Pages\AccessGovernance;
use App\Filament\Pages\ApiConversations;
use App\Filament\Pages\DataPosture;
use App\Filament\Pages\MissedAssets;
use App\Filament\Resources\ApplicationResource;
use App\Filament\Resources\AssetResource;
use App\Filament\Resources\DataAssetResource;
use App\Filament\Resources\NonHumanIdentityResource;
use App\Models\Application;
use App\Models\Asset;
use App\Models\DataAsset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Models\NonHumanIdentity;
use App\Models\ServiceStatusSnapshot;
use App\Models\User;
use App\Services\Assets\AgentCoverageReport;
use App\Services\Estate\HomepageCatalog;
use App\Services\Secrets\OpenBaoClient;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only aggregate for the estate and access control plane.
 *
 * Sources remain authoritative for their own records; this service only joins
 * them into one governance view. It never returns a source configuration or
 * secret value.
 */
final class EstateOverview
{
    public function __construct(
        private readonly AgentCoverageReport $coverage,
        private readonly OpenBaoClient $openBao,
        private readonly HomepageCatalog $homepageCatalog,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(?User $user): array
    {
        $can = static fn (string $model): bool => $user !== null
            && Gate::forUser($user)->allows('viewAny', $model);

        $canAssets = $can(Asset::class);
        $canApplications = $can(Application::class);
        $canDataAssets = $can(DataAsset::class);
        $canIdentities = $can(NonHumanIdentity::class);
        $canFindings = $can(Finding::class);

        $assets = $canAssets ? $this->assets() : null;
        $applications = $canApplications ? $this->applications() : null;
        $dataAssets = $canDataAssets ? $this->dataAssets() : null;
        $identities = $canIdentities ? $this->identities() : null;
        $sources = $this->evidenceSources();
        $coverage = $canAssets ? $this->coverage($sources) : null;
        $catalog = $canDataAssets || $canAssets ? $this->catalog() : null;
        $platforms = $this->platforms($sources, $identities, $catalog);

        return [
            'assets' => $assets,
            'applications' => $applications,
            'data_assets' => $dataAssets,
            'identities' => $identities,
            'evidence_sources' => $sources,
            'coverage' => $coverage,
            'catalog' => $catalog,
            'platforms' => $platforms,
            'open_findings' => $canFindings ? Finding::query()->open()->count() : null,
            'can_manage_sources' => $user !== null && $user->isAdmin(),
            'links' => [
                'assets' => $canAssets ? AssetResource::getUrl() : null,
                'applications' => $canApplications ? ApplicationResource::getUrl() : null,
                'data_assets' => $canDataAssets ? DataAssetResource::getUrl() : null,
                'identities' => $canIdentities ? NonHumanIdentityResource::getUrl() : null,
                'coverage' => $canAssets ? MissedAssets::getUrl() : null,
                'data_posture' => DataPosture::getUrl(),
                'access' => AccessGovernance::getUrl(),
                'api_conversations' => ApiConversations::getUrl(),
                'evidence_sources' => $user !== null && $user->isAdmin()
                    ? EvidenceSourceResource::getUrl()
                    : null,
            ],
        ];
    }

    /**
     * @return array{total: int, active: int, owned: int, covered: int, percent: float|null}
     */
    private function assets(): array
    {
        $total = Asset::query()->count();
        $active = Asset::query()->where('is_active', true)->count();
        $owned = Asset::query()->whereNotNull('assigned_to_user_id')->count();

        $summary = $this->coverage->build()['summary'];
        $covered = (int) ($summary['wazuh_covered'] ?? 0) + (int) ($summary['patchmon_covered'] ?? 0);

        return [
            'total' => $total,
            'active' => $active,
            'owned' => $owned,
            'covered' => $covered,
            'percent' => $total > 0 ? round($owned / $total * 100, 1) : null,
        ];
    }

    /**
     * @return array{total: int, discovered: int, approved: int}
     */
    private function applications(): array
    {
        return [
            'total' => Application::query()->count(),
            'discovered' => Application::query()->where('status', ApplicationStatus::DISCOVERED->value)->count(),
            'approved' => Application::query()->where('status', ApplicationStatus::APPROVED->value)->count(),
        ];
    }

    /**
     * @return array{total: int, active: int, classified: int}
     */
    private function dataAssets(): array
    {
        return [
            'total' => DataAsset::query()->count(),
            'active' => DataAsset::query()->where('is_active', true)->count(),
            'classified' => DataAsset::query()->whereNotNull('classification_id')->count(),
        ];
    }

    /**
     * @return array{total: int, with_reference: int, rotation_due: int}
     */
    private function identities(): array
    {
        return [
            'total' => NonHumanIdentity::query()->count(),
            'with_reference' => NonHumanIdentity::query()->whereNotNull('secret_reference')->count(),
            'rotation_due' => NonHumanIdentity::query()
                ->whereNotNull('next_rotation_at')
                ->whereDate('next_rotation_at', '<', today())
                ->count(),
        ];
    }

    /**
     * @return array<int, array{id: int, name: string, type: string, enabled: bool, push: bool, records: int, health: string, health_color: string, last_success: CarbonInterface|null}>
     */
    private function evidenceSources(): array
    {
        return EvidenceSource::query()
            ->withMax('records', 'collected_at')
            ->withCount('records')
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'enabled', 'health_status', 'last_successful_at'])
            ->map(function (EvidenceSource $source): array {
                $push = $source->isPushSource();
                $records = (int) ($source->records_count ?? 0);
                $latest = $source->records_max_collected_at ?? null;
                $latestAt = is_string($latest) && $latest !== ''
                    ? CarbonImmutable::parse($latest)
                    : null;
                $healthColor = $source->health_status?->getColor();

                return [
                    'id' => (int) $source->getKey(),
                    'name' => (string) $source->name,
                    'type' => $push ? __('pages.estate.sources_type_push') : ($source->type?->getLabel() ?? '—'),
                    'enabled' => (bool) $source->enabled,
                    'push' => $push,
                    'records' => $records,
                    'health' => $push
                        ? ($records > 0 ? __('pages.estate.sources_receiving') : __('pages.estate.sources_no_data'))
                        : ($source->health_status?->getLabel() ?? 'Unknown'),
                    'health_color' => $push
                        ? ($records > 0 ? 'success' : 'gray')
                        : (is_string($healthColor) ? $healthColor : 'gray'),
                    'last_success' => $push ? $latestAt : $source->last_successful_at,
                ];
            })
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $sources
     * @return array{summary: array<string, mixed>, sources: array<string, bool>, gaps: array<int, array<string, mixed>>}
     */
    private function coverage(array $sources): array
    {
        $report = $this->coverage->build();
        $priority = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

        $gaps = collect($report['rows'])
            ->filter(fn (array $row): bool => ($row['gaps'] ?? []) !== [] || ($row['documented'] ?? true) === false)
            ->sortBy(fn (array $row): array => [
                $priority[$row['priority'] ?? 'low'] ?? 3,
                (string) ($row['asset_name'] ?? ''),
            ])
            ->take(8)
            ->map(fn (array $row): array => [
                'asset_id' => $row['asset_id'] ?? null,
                'asset_name' => (string) ($row['asset_name'] ?? 'Unmapped host'),
                'documented' => (bool) ($row['documented'] ?? false),
                'priority' => (string) ($row['priority'] ?? 'low'),
                'gaps' => array_values($row['gaps'] ?? []),
            ])
            ->values()
            ->all();

        return [
            'summary' => $report['summary'],
            'sources' => $report['sources'],
            'gaps' => $gaps,
        ];
    }

    /**
     * @return array{
     *     configured: bool,
     *     services: int,
     *     tables: int,
     *     columns: int,
     *     owned: int,
     *     classified: int,
     *     owner_percent: float|null,
     *     classified_percent: float|null,
     *     last_collected: CarbonInterface|null,
     *     rows: array<int, array<string, mixed>>
     * }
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

        $tables = 0;
        $columns = 0;
        $owned = 0;
        $classified = 0;
        $lastCollected = null;
        $rows = [];
        $inventory = EvidenceRecord::query()
            ->where('evidence_type', 'catalog-inventory')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();
        $inventoryCounts = is_array($inventory?->payload['counts'] ?? null) ? $inventory->payload['counts'] : [];
        $inventoryServices = is_array($inventory?->payload['services'] ?? null) ? count($inventory->payload['services']) : 0;
        $databases = (int) ($inventoryCounts['databases'] ?? 0);
        $schemas = (int) ($inventoryCounts['schemas'] ?? 0);

        if ($inventory?->collected_at instanceof CarbonInterface
            && ($lastCollected === null || $inventory->collected_at->gt($lastCollected))) {
            $lastCollected = $inventory->collected_at;
        }

        foreach ($records as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];

            if (($payload['reason'] ?? null) === 'no_tables') {
                continue;
            }

            $rowTables = (int) ($payload['tableCount'] ?? 0);
            $rowOwned = (int) ($payload['ownedTableCount'] ?? 0);
            $rowClassified = (int) ($payload['classifiedTableCount'] ?? 0);
            $service = is_array($payload['service'] ?? null) ? $payload['service'] : [];

            $tables += $rowTables;
            $columns += (int) ($payload['columnCount'] ?? 0);
            $owned += $rowOwned;
            $classified += $rowClassified;

            $collected = $record->collected_at;

            if ($collected instanceof CarbonInterface && ($lastCollected === null || $collected->gt($lastCollected))) {
                $lastCollected = $collected;
            }

            $rows[] = [
                'name' => (string) ($service['name'] ?? $record->external_id),
                'type' => (string) ($service['type'] ?? '—'),
                'tables' => $rowTables,
                'columns' => (int) ($payload['columnCount'] ?? 0),
                'owned' => $rowOwned,
                'classified' => $rowClassified,
                'owner_percent' => $rowTables > 0 ? round($rowOwned / $rowTables * 100, 1) : null,
                'classified_percent' => $rowTables > 0 ? round($rowClassified / $rowTables * 100, 1) : null,
                'status' => $record->status?->getLabel() ?? 'Unknown',
                'status_color' => $record->status?->getColor() ?? 'gray',
            ];
        }

        $hasGovernance = $records->isNotEmpty();

        return [
            'configured' => $hasGovernance || $inventory !== null,
            'services' => count($rows) > 0
                ? count($rows)
                : ((int) ($inventoryCounts['databaseServices'] ?? 0) ?: $inventoryServices),
            'databases' => $databases,
            'schemas' => $schemas,
            'tables' => $tables > 0 ? $tables : (int) ($inventoryCounts['tables'] ?? 0),
            'columns' => $columns > 0 ? $columns : (int) ($inventoryCounts['columns'] ?? 0),
            'owned' => $owned,
            'classified' => $classified,
            'owner_percent' => $hasGovernance && $tables > 0 ? round($owned / $tables * 100, 1) : null,
            'classified_percent' => $hasGovernance && $tables > 0 ? round($classified / $tables * 100, 1) : null,
            'last_collected' => $lastCollected,
            'rows' => collect($rows)->sortBy('name')->values()->all(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $sources
     * @param  array<string, mixed>|null  $identities
     * @param  array<string, mixed>|null  $catalog
     * @return array<int, array{key: string, label: string, role: string, status: string, tone: string, detail: string, url: string|null}>
     */
    private function platforms(array $sources, ?array $identities, ?array $catalog): array
    {
        $sourceFor = function (EvidenceSourceType $type) use ($sources): ?array {
            foreach ($sources as $source) {
                if ($source['type'] === $type->getLabel()) {
                    return $source;
                }
            }

            return null;
        };

        $sourceStatus = function (EvidenceSourceType $type) use ($sourceFor): array {
            $source = $sourceFor($type);

            if ($source === null) {
                return ['status' => __('pages.estate.platform_status.not_connected'), 'tone' => 'warning', 'detail' => __('pages.estate.platforms.not_configured')];
            }

            if (! $source['enabled']) {
                return ['status' => __('pages.estate.platform_status.disabled'), 'tone' => 'warning', 'detail' => __('pages.estate.platforms.source_disabled')];
            }

            return [
                'status' => $source['health'],
                'tone' => match ($source['health']) {
                    'Healthy' => 'success',
                    'Degraded' => 'warning',
                    'Unhealthy' => 'danger',
                    default => 'neutral',
                },
                'detail' => $source['last_success'] !== null
                    ? __('pages.estate.platforms.last_success', ['time' => $source['last_success']->diffForHumans()])
                    : __('pages.estate.platforms.never_collected'),
            ];
        };

        $authentik = filled(config('services.authentik.base_url')) && filled(config('services.authentik.client_id'));
        $openBao = $this->openBao->configured();
        $metadata = $sourceStatus(EvidenceSourceType::OpenMetadata);
        $wazuh = $sourceStatus(EvidenceSourceType::Wazuh);
        $patchmon = $sourceStatus(EvidenceSourceType::Patchmon);
        $homepage = $this->homepageCatalog->summary();
        $authentikUrl = $this->safeHttpUrl(config('services.authentik.base_url'));
        $openBaoBase = $this->safeHttpUrl(config('services.openbao.base_url'));
        $openBaoUrl = $openBaoBase !== null ? rtrim($openBaoBase, '/').'/ui/' : null;
        $metadataUrl = $this->openMetadataUrl();
        $forgejoUrl = $this->safeHttpUrl(config('command_centre.services.forgejo.admin_url'));
        $opnsenseUrl = $this->safeHttpUrl(config('command_centre.services.opnsense.admin_url'));
        $snapshots = ServiceStatusSnapshot::query()->get()->keyBy('service_key');
        $staleMinutes = max(1, (int) config('command_centre.probe.stale_after_minutes', 15));

        $probeStatus = function (string $key, bool $configured, string $configuredTone = 'success') use ($snapshots, $staleMinutes): array {
            if (! $configured) {
                return [
                    'status' => __('pages.estate.platform_status.not_connected'),
                    'tone' => 'warning',
                ];
            }

            /** @var ServiceStatusSnapshot|null $snapshot */
            $snapshot = $snapshots->get($key);

            if ($snapshot === null) {
                return [
                    'status' => __('pages.estate.platform_status.configured'),
                    'tone' => $configuredTone,
                ];
            }

            $stale = $snapshot->checked_at->lt(now()->subMinutes($staleMinutes));
            $statusKey = $stale ? 'stale' : (string) $snapshot->status;
            $status = __('command_centre.statuses.'.$statusKey);
            $status = is_string($status) && $status !== 'command_centre.statuses.'.$statusKey
                ? $status
                : __('pages.estate.platform_status.configured');

            return [
                'status' => $status,
                'tone' => match (true) {
                    $stale => 'warning',
                    $snapshot->status === 'healthy' => 'success',
                    $snapshot->status === 'degraded' => 'warning',
                    $snapshot->status === 'down' => 'danger',
                    default => $configuredTone,
                },
            ];
        };

        $authentikStatus = $probeStatus('authentik', $authentik);
        $openBaoStatus = $probeStatus('openbao', $openBao);
        $forgejoStatus = $probeStatus('forgejo', $forgejoUrl !== null);
        $opnsenseKey = NonHumanIdentity::query()
            ->where('system', 'OPNsense')
            ->whereNotNull('secret_reference')
            ->exists();
        $opnsenseStatus = $probeStatus('opnsense', $opnsenseUrl !== null, $opnsenseKey ? 'success' : 'warning');
        if ($opnsenseUrl === null || ! $opnsenseKey) {
            $opnsenseStatus['tone'] = 'warning';
        }
        $homepageUrl = $this->safeHttpUrl(config('services.homepage.portal_url'))
            ?? 'https://homepage.swocts.com';

        return array_values(array_filter([
            [
                'key' => 'authentik',
                'label' => 'Authentik',
                'role' => __('pages.estate.platforms.identity'),
                'status' => $authentikStatus['status'],
                'tone' => $authentikStatus['tone'],
                'detail' => $authentik ? __('pages.estate.platforms.authentik_ready') : __('pages.estate.platforms.not_configured'),
                'url' => $authentikUrl,
            ],
            [
                'key' => 'openbao',
                'label' => 'OpenBao',
                'role' => __('pages.estate.platforms.secrets'),
                'status' => $openBaoStatus['status'],
                'tone' => $openBaoStatus['tone'],
                'detail' => $openBao
                    ? __('pages.estate.platforms.openbao_ready', ['count' => $identities['with_reference'] ?? 0])
                    : __('pages.estate.platforms.openbao_missing'),
                'url' => $openBaoUrl,
            ],
            [
                'key' => 'opnsense',
                'label' => 'OPNsense',
                'role' => __('pages.estate.platforms.network'),
                'status' => $opnsenseStatus['status'],
                'tone' => $opnsenseStatus['tone'],
                'detail' => $opnsenseUrl === null
                    ? __('pages.estate.platforms.not_configured')
                    : ($opnsenseKey
                        ? __('pages.estate.platforms.opnsense_ready')
                        : __('pages.estate.platforms.opnsense_pending')),
                'url' => $opnsenseUrl,
            ],
            [
                'key' => 'openmetadata',
                'label' => 'OpenMetadata',
                'role' => __('pages.estate.platforms.catalog'),
                'status' => $metadata['status'],
                'tone' => $metadata['tone'],
                'detail' => $catalog['configured'] ?? false
                    ? __('pages.estate.platforms.catalog_ready', [
                        'services' => $catalog['services'],
                        'databases' => $catalog['databases'] ?? 0,
                        'schemas' => $catalog['schemas'] ?? 0,
                        'tables' => number_format($catalog['tables']),
                        'columns' => number_format($catalog['columns'] ?? 0),
                    ])
                    : $metadata['detail'],
                'url' => $metadataUrl ?? DataPosture::getUrl(),
            ],
            [
                'key' => 'homepage',
                'label' => 'Homepage',
                'role' => __('pages.estate.platforms.homepage'),
                'status' => $homepage['configured']
                    ? __('pages.estate.platform_status.configured')
                    : __('pages.estate.platform_status.not_connected'),
                'tone' => $homepage['reachable'] ? 'success' : 'warning',
                'detail' => $homepage['reachable']
                    ? __('pages.estate.platforms.homepage_ready', [
                        'categories' => $homepage['categories'] ?? 0,
                        'services' => $homepage['services'] ?? 0,
                        'links' => $homepage['links'] ?? 0,
                    ])
                    : ($homepage['configured']
                        ? __('pages.estate.platforms.homepage_unavailable')
                        : __('pages.estate.platforms.homepage_missing')),
                'url' => $homepageUrl,
            ],
            [
                'key' => 'wazuh',
                'label' => 'Wazuh',
                'role' => __('pages.estate.platforms.endpoint'),
                'status' => $wazuh['status'],
                'tone' => $wazuh['tone'],
                'detail' => $wazuh['detail'],
                'url' => MissedAssets::getUrl(),
            ],
            [
                'key' => 'patchmon',
                'label' => 'PatchMon',
                'role' => __('pages.estate.platforms.patching'),
                'status' => $patchmon['status'],
                'tone' => $patchmon['tone'],
                'detail' => $patchmon['detail'],
                'url' => MissedAssets::getUrl(),
            ],
            [
                'key' => 'forgejo',
                'label' => 'Forgejo',
                'role' => __('pages.estate.platforms.source_control'),
                'status' => $forgejoStatus['status'],
                'tone' => $forgejoStatus['tone'],
                'detail' => $forgejoUrl !== null
                    ? __('pages.estate.platforms.forgejo_ready')
                    : __('pages.estate.platforms.forgejo_missing'),
                'url' => $forgejoUrl,
            ],
        ]));
    }

    private function openMetadataUrl(): ?string
    {
        $source = EvidenceSource::query()
            ->where('type', EvidenceSourceType::OpenMetadata)
            ->first();

        $configuration = $source?->configuration;
        $baseUrl = is_array($configuration) ? ($configuration['base_url'] ?? null) : null;

        if (! is_string($baseUrl) || trim($baseUrl) === '') {
            return null;
        }

        $ui = (string) preg_replace('#/api(?:/v1)?/?$#i', '', rtrim(trim($baseUrl), '/'));

        return $this->safeHttpUrl($ui);
    }

    private function safeHttpUrl(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $url = trim($value);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true)
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return $url;
    }
}
