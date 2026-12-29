<?php

namespace App\Services\CommandCentre;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceHealth;
use App\Enums\EvidenceSourceType;
use App\Filament\Pages\ApiConversations;
use App\Filament\Pages\DataPosture;
use App\Filament\Pages\DlpQuality;
use App\Filament\Pages\Estate;
use App\Filament\Pages\FrameworkMatrix;
use App\Filament\Pages\NetworkPosture;
use App\Filament\Pages\SqlCompliance;
use App\Filament\Resources\EvidenceRecordResource;
use App\Filament\Resources\FindingResource;
use App\Filament\Resources\NonHumanIdentityResource;
use App\Models\ApiConversationEvent;
use App\Models\Asset;
use App\Models\CommandCentreAction;
use App\Models\ControlValidation;
use App\Models\DlpFinding;
use App\Models\DlpPolicy;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Models\NonHumanIdentity;
use App\Models\ServiceStatusSnapshot;
use App\Models\User;
use App\Services\Data\SqlComplianceReview;
use App\Services\Dlp\DlpQualityMetrics;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Route;

/**
 * Read-only aggregation for the command centre dashboard.
 *
 * It combines service registry metadata, cached probe snapshots, actual API
 * conversation metadata, GRC counts and OpenMetadata catalog data. It never
 * performs a network call and never returns a secret.
 */
final class CommandCentreOverview
{
    public function __construct(
        private readonly CommandCentreAuthorizer $authorizer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(?User $user): array
    {
        $services = $this->services($user);
        $conversations = $this->conversations();
        $catalog = $this->catalog();
        $sqlCompliance = $this->sqlCompliance();
        $posture = $this->posture();
        $dlp = $this->dlp($user);
        $policy = $this->policy($user, $services);
        $zeroTrust = $this->zeroTrust($services);

        return [
            'services' => $services,
            'conversations' => $conversations,
            'catalog' => $catalog,
            'sql_compliance' => $sqlCompliance,
            'posture' => $posture,
            'dlp' => $dlp,
            'policy' => $policy,
            'zero_trust' => $zeroTrust,
            'queue' => $this->actionQueue($services, $conversations, $catalog, $sqlCompliance, $posture, $zeroTrust, $dlp),
            'recent_actions' => $this->recentActions($user),
            'links' => [
                'estate' => Estate::getUrl(),
                'api_conversations' => ApiConversations::getUrl(),
                'data_posture' => DataPosture::getUrl(),
                'sql_compliance' => SqlCompliance::getUrl(),
                'evidence_records' => EvidenceRecordResource::getUrl(),
                'findings' => FindingResource::getUrl(),
                'identities' => NonHumanIdentityResource::getUrl(),
                'matrix' => FrameworkMatrix::getUrl(),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function services(?User $user): array
    {
        $registry = config('command_centre.services', []);
        $snapshots = ServiceStatusSnapshot::query()->get()->keyBy('service_key');
        $staleMinutes = max(1, (int) config('command_centre.probe.stale_after_minutes', 15));
        $out = [];

        if (! is_array($registry)) {
            return [];
        }

        foreach ($registry as $key => $service) {
            if (! is_string($key) || ! is_array($service)) {
                continue;
            }

            /** @var ServiceStatusSnapshot|null $snapshot */
            $snapshot = $snapshots->get($key);
            $status = $snapshot?->status ?? 'unknown';
            $stale = $snapshot === null || $snapshot->checked_at->lt(now()->subMinutes($staleMinutes));
            $prefix = 'command_centre.services.'.$key;
            $label = __($prefix.'.label');
            $role = __($prefix.'.role');
            $description = __($prefix.'.description');

            $out[] = [
                'key' => $key,
                'label' => is_string($label) && $label !== $prefix.'.label' ? $label : ucfirst($key),
                'role' => is_string($role) && $role !== $prefix.'.role' ? $role : ($service['category'] ?? ''),
                'description' => is_string($description) && $description !== $prefix.'.description' ? $description : '',
                'category' => (string) ($service['category'] ?? 'service'),
                'criticality' => (string) ($service['criticality'] ?? 'medium'),
                'environment' => (string) ($service['environment'] ?? 'production'),
                'owner_label' => (string) ($service['owner_label'] ?? ''),
                'status' => $status,
                'stale' => $stale,
                'http_status' => $snapshot?->http_status,
                'latency_ms' => $snapshot?->latency_ms,
                'error_message' => $snapshot?->error_message,
                'checked_at' => $snapshot?->checked_at,
                'admin_url' => $service['admin_url'] ?? null,
                'api_target' => $service['api_target'] ?? null,
                'zero_trust' => is_array(config('command_centre.zero_trust.'.$key))
                    ? config('command_centre.zero_trust.'.$key)
                    : [],
                'console' => $this->authorizer->decide($user, 'open_admin_console', $key)->toArray(),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function conversations(): array
    {
        $events = ApiConversationEvent::query()
            ->since(now()->subDay())
            ->orderByDesc('occurred_at')
            ->limit(5000)
            ->get();

        $failed = $events->where('success', false)->count();
        $total = $events->count();
        $latencies = $events->pluck('latency_ms')->filter(fn (mixed $value): bool => is_numeric($value));
        $byTarget = [];

        foreach ($events as $event) {
            $target = $event->target_app;
            if (! is_string($target) || $target === '') {
                continue;
            }
            $byTarget[$target] ??= ['calls' => 0, 'failures' => 0, 'latency_total' => 0, 'latency_count' => 0, 'last' => null];
            $byTarget[$target]['calls']++;
            if (! $event->success) {
                $byTarget[$target]['failures']++;
            }
            if ($event->latency_ms !== null) {
                $byTarget[$target]['latency_total'] += $event->latency_ms;
                $byTarget[$target]['latency_count']++;
            }
            if ($byTarget[$target]['last'] === null) {
                $byTarget[$target]['last'] = $event->occurred_at;
            }
        }

        foreach ($byTarget as &$item) {
            $item['avg_latency'] = $item['latency_count'] > 0
                ? (int) round($item['latency_total'] / $item['latency_count'])
                : null;
        }
        unset($item);

        $recentFailures = $events
            ->where('success', false)
            ->take(5)
            ->map(fn (ApiConversationEvent $event): array => [
                'occurred_at' => $event->occurred_at,
                'source_app' => $event->source_app,
                'target_app' => $event->target_app,
                'method' => $event->method,
                'path' => $event->path,
                'status_code' => $event->status_code,
                'error_class' => $event->error_class,
                'error_message' => $event->error_message,
            ])
            ->values()
            ->all();

        return [
            'total' => $total,
            'failed' => $failed,
            'success_rate' => $total > 0 ? round(($total - $failed) / $total * 100, 1) : null,
            'avg_latency' => $latencies->isNotEmpty() ? (int) round((float) $latencies->avg()) : null,
            'by_target' => $byTarget,
            'recent_failures' => $recentFailures,
            'last' => $events->first()?->occurred_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function catalog(): array
    {
        $inventoryRecord = EvidenceRecord::query()
            ->where('evidence_type', 'catalog-inventory')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();

        $ids = EvidenceRecord::query()
            ->selectRaw('max(id)')
            ->where('evidence_type', 'catalog-governance')
            ->groupBy('external_id');

        $governance = EvidenceRecord::query()
            ->whereIn('id', $ids)
            ->orderByDesc('collected_at')
            ->get();

        $rows = [];
        $tables = 0;
        $columns = 0;
        $owned = 0;
        $classified = 0;
        $topTags = [];
        $mapped = [];
        $lastCollected = $inventoryRecord?->collected_at;

        foreach ($governance as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];
            if (($payload['reason'] ?? null) === 'no_tables') {
                continue;
            }
            $service = is_array($payload['service'] ?? null) ? $payload['service'] : [];
            $rowTables = (int) ($payload['tableCount'] ?? 0);
            $rowColumns = (int) ($payload['columnCount'] ?? 0);
            $rowOwned = (int) ($payload['ownedTableCount'] ?? 0);
            $rowClassified = (int) ($payload['classifiedTableCount'] ?? 0);
            $tables += $rowTables;
            $columns += $rowColumns;
            $owned += $rowOwned;
            $classified += $rowClassified;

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

            $collected = $record->collected_at;
            if ($collected instanceof CarbonInterface && ($lastCollected === null || $collected->gt($lastCollected))) {
                $lastCollected = $collected;
            }

            $rows[] = [
                'name' => (string) ($service['name'] ?? $record->external_id),
                'type' => (string) ($service['type'] ?? '—'),
                'tables' => $rowTables,
                'columns' => $rowColumns,
                'owned' => $rowOwned,
                'classified' => $rowClassified,
                'owner_percent' => $rowTables > 0 ? round($rowOwned / $rowTables * 100, 1) : null,
                'classified_percent' => $rowTables > 0 ? round($rowClassified / $rowTables * 100, 1) : null,
                'status' => $record->status?->getLabel() ?? 'Unknown',
                'status_color' => $record->status?->getColor() ?? 'gray',
            ];
        }

        $inventoryPayload = $inventoryRecord !== null && is_array($inventoryRecord->payload)
            ? $inventoryRecord->payload
            : [];
        $counts = is_array($inventoryPayload['counts'] ?? null) ? $inventoryPayload['counts'] : [];
        $sources = is_array($inventoryPayload['services'] ?? null) ? $inventoryPayload['services'] : [];
        $databases = is_array($inventoryPayload['databases'] ?? null) ? $inventoryPayload['databases'] : [];
        $quality = is_array($inventoryPayload['dataQuality'] ?? null) ? $inventoryPayload['dataQuality'] : [];

        arsort($topTags);
        arsort($mapped);

        $hasDatabaseEvidence = EvidenceRecord::query()
            ->where('evidence_type', 'catalog-database')
            ->exists();

        return [
            'configured' => $governance->isNotEmpty() || $inventoryRecord !== null || $hasDatabaseEvidence,
            'inventory' => [
                'database_services' => (int) ($counts['databaseServices'] ?? count($sources)),
                'databases' => (int) ($counts['databases'] ?? count($databases)),
                'schemas' => (int) ($counts['schemas'] ?? 0),
                'tables' => (int) ($counts['tables'] ?? $tables),
                'columns' => (int) ($counts['columns'] ?? $columns),
                'pipelines' => (int) ($counts['pipelines'] ?? 0),
                'dashboards' => (int) ($counts['dashboards'] ?? 0),
                'topics' => (int) ($counts['topics'] ?? 0),
                'ml_models' => (int) ($counts['mlModels'] ?? 0),
                'domains' => (int) ($counts['domains'] ?? 0),
                'glossaries' => (int) ($counts['glossaries'] ?? 0),
                'test_cases' => (int) ($counts['testCases'] ?? $quality['total'] ?? 0),
                'quality_failed' => (int) ($quality['failed'] ?? 0),
                'quality_pass_rate' => $quality['passRate'] ?? null,
            ],
            'summary' => [
                'services' => count($rows),
                'tables' => $tables > 0 ? $tables : (int) ($counts['tables'] ?? 0),
                'columns' => $columns > 0 ? $columns : (int) ($counts['columns'] ?? 0),
                'owned' => $owned,
                'classified' => $classified,
                'owner_percent' => $tables > 0 ? round($owned / $tables * 100, 1) : null,
                'classified_percent' => $tables > 0 ? round($classified / $tables * 100, 1) : null,
            ],
            'services' => collect($rows)->sortBy('name')->values()->all(),
            'catalog_sources' => $sources,
            'databases' => $databases,
            'top_tags' => array_slice($topTags, 0, 8, true),
            'mapped_classifications' => $mapped,
            'last_collected' => $lastCollected,
            'stale' => $lastCollected === null || $lastCollected->lt(now()->subDays(2)),
            'openmetadata_url' => $this->openMetadataUrl(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sqlCompliance(): array
    {
        $overview = app(SqlComplianceReview::class)->overview();
        $rows = collect($overview['rows']);

        return [
            'summary' => $overview['summary'],
            'pending_databases' => $rows->where('status', 'pending')->pluck('database')->take(6)->values()->all(),
            'changed_count' => $rows->where('catalog_updated_since_review', true)->count(),
            'url' => SqlCompliance::getUrl(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function posture(): array
    {
        $failedChecks = ControlValidation::query()
            ->where('status', ControlStatus::Failed)
            ->where('evaluated_at', '>=', now()->subDay())
            ->count();
        $unknownChecks = ControlValidation::query()
            ->where('status', ControlStatus::Unknown)
            ->where('evaluated_at', '>=', now()->subDay())
            ->count();
        $openFindings = Finding::query()->open()->count();
        $overdueFindings = Finding::query()->open()
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->count();
        $sources = EvidenceSource::query()->get(['id', 'name', 'enabled', 'health_status', 'last_successful_at']);
        $unhealthySources = $sources->filter(fn (EvidenceSource $source): bool => $source->enabled
            && $source->health_status !== EvidenceSourceHealth::Healthy)->count();
        $rotationDue = NonHumanIdentity::query()
            ->whereNotNull('next_rotation_at')
            ->whereDate('next_rotation_at', '<', today())
            ->count();
        $assetsTotal = Asset::query()->count();
        $assetsOwned = Asset::query()->whereNotNull('assigned_to_user_id')->count();

        $firmwareRecord = EvidenceRecord::query()
            ->where('evidence_type', 'opnsense-firmware')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();
        $firmwarePayload = $firmwareRecord !== null && is_array($firmwareRecord->payload) ? $firmwareRecord->payload : [];
        $firmware = $firmwareRecord === null ? null : [
            'status' => $firmwareRecord->status?->value ?? 'unknown',
            'version' => is_string($firmwarePayload['product_version'] ?? null) ? $firmwarePayload['product_version'] : null,
            'upgrade_count' => (int) ($firmwarePayload['upgrade_package_count'] ?? 0),
            'needs_reboot' => (bool) ($firmwarePayload['needs_reboot'] ?? false),
            'collected_at' => $firmwareRecord->collected_at,
        ];

        $policyRecord = EvidenceRecord::query()
            ->where('evidence_type', 'patch-policy')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();
        $policyPayload = $policyRecord !== null && is_array($policyRecord->payload) ? $policyRecord->payload : [];
        $policyCount = $policyRecord === null ? null : (int) ($policyPayload['policyCount'] ?? 0);
        $unassignedPolicies = $policyRecord === null ? null : (int) ($policyPayload['unassignedPolicies'] ?? 0);

        return [
            'failed_checks' => $failedChecks,
            'unknown_checks' => $unknownChecks,
            'open_findings' => $openFindings,
            'overdue_findings' => $overdueFindings,
            'unhealthy_sources' => $unhealthySources,
            'enabled_sources' => $sources->where('enabled', true)->count(),
            'rotation_due' => $rotationDue,
            'assets_total' => $assetsTotal,
            'assets_owned' => $assetsOwned,
            'patch_policy_count' => $policyCount,
            'patch_policy_unassigned' => $unassignedPolicies,
            'patch_policy_collected_at' => $policyRecord?->collected_at,
            'opnsense_firmware' => $firmware,
            'evidence_completeness' => $sources->isNotEmpty()
                ? round($sources->where('enabled', true)->filter(fn (EvidenceSource $s): bool => $s->health_status === EvidenceSourceHealth::Healthy)->count() / max(1, $sources->where('enabled', true)->count()) * 100, 1)
                : null,
            'sources' => $sources->map(fn (EvidenceSource $s): array => [
                'id' => $s->getKey(),
                'name' => $s->name,
                'enabled' => (bool) $s->enabled,
                'health' => $s->health_status?->getLabel() ?? 'Unknown',
                'health_color' => $s->health_status?->getColor() ?? 'gray',
                'last_successful_at' => $s->last_successful_at,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $services
     * @return array<string, mixed>
     */
    private function policy(?User $user, array $services): array
    {
        $decisions = [];
        foreach (CommandCentreAuthorizer::ACTIONS as $action) {
            if ($action === 'open_admin_console' || $action === 'run_maintenance' || $action === 'destructive') {
                continue;
            }
            $decisions[$action] = $this->authorizer->decide($user, $action)->toArray();
        }

        $samples = [];
        foreach ($services as $service) {
            $key = $service['key'];
            $samples[$key] = [
                'console' => $this->authorizer->decide($user, 'open_admin_console', $key)->toArray(),
                'maintenance' => $this->authorizer->decide($user, 'run_maintenance', $key)->toArray(),
                'destructive' => $this->authorizer->decide($user, 'destructive', $key)->toArray(),
            ];
        }

        return [
            'role' => $user?->role()?->getLabel() ?? 'Guest',
            'role_description' => $user?->role()?->description() ?? '',
            'mfa' => $user !== null && method_exists($user, 'hasConfirmedTwoFactor') && $user->hasConfirmedTwoFactor(),
            'owned_services' => $user === null ? [] : array_values(array_filter($services, fn (array $service): bool => $this->authorizer->isOwner($user, [
                'owner_email' => config('command_centre.services.'.$service['key'].'.owner_email'),
            ]))),
            'decisions' => $decisions,
            'service_decisions' => $samples,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $services
     * @param  array<string, mixed>  $conversations
     * @param  array<string, mixed>  $catalog
     * @param  array<string, mixed>  $sqlCompliance
     * @param  array<string, mixed>  $posture
     * @param  array<string, mixed>  $zeroTrust
     * @param  array<string, mixed>  $dlp
     * @return array<int, array<string, mixed>>
     */
    private function actionQueue(array $services, array $conversations, array $catalog, array $sqlCompliance, array $posture, array $zeroTrust, array $dlp): array
    {
        $items = [];

        foreach ($services as $service) {
            if ($service['status'] === 'healthy' && ! $service['stale']) {
                continue;
            }
            $severity = match (true) {
                $service['status'] === 'down' => 'critical',
                $service['status'] === 'degraded', $service['status'] === 'unknown' => 'warning',
                $service['stale'] => 'warning',
                default => 'info',
            };
            $items[] = [
                'severity' => $severity,
                'title' => __('command_centre.queue.service_issue', ['service' => $service['label']]),
                'detail' => $service['status'] === 'unknown'
                    ? __('command_centre.queue.service_unchecked')
                    : ($service['error_message'] ?: __('command_centre.queue.status_stale', ['status' => $service['status']])),
                'url' => $this->serviceTrafficUrl($service['api_target']),
                'label' => __('command_centre.queue.view_service'),
            ];
        }

        if (($conversations['failed'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.api_failures', ['count' => $conversations['failed']]),
                'detail' => __('command_centre.queue.api_failures_detail'),
                'url' => ApiConversations::getUrl(['direction' => 'outbound']),
                'label' => __('command_centre.queue.view_conversations'),
            ];
        }

        if (($posture['overdue_findings'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'critical',
                'title' => __('command_centre.queue.overdue_findings', ['count' => $posture['overdue_findings']]),
                'detail' => __('command_centre.queue.overdue_findings_detail'),
                'url' => FindingResource::getUrl(),
                'label' => __('command_centre.queue.view_findings'),
            ];
        }

        if (($posture['failed_checks'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.failed_checks', ['count' => $posture['failed_checks']]),
                'detail' => __('command_centre.queue.failed_checks_detail'),
                'url' => FrameworkMatrix::getUrl(),
                'label' => __('command_centre.queue.view_matrix'),
            ];
        }

        if (($posture['unhealthy_sources'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.unhealthy_sources', ['count' => $posture['unhealthy_sources']]),
                'detail' => __('command_centre.queue.unhealthy_sources_detail'),
                'url' => Estate::getUrl(),
                'label' => __('command_centre.queue.view_estate'),
            ];
        }

        if (($posture['rotation_due'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.rotation_due', ['count' => $posture['rotation_due']]),
                'detail' => __('command_centre.queue.rotation_due_detail'),
                'url' => NonHumanIdentityResource::getUrl(),
                'label' => __('command_centre.queue.view_identities'),
            ];
        }

        if (($posture['patch_policy_count'] ?? null) !== null && (int) $posture['patch_policy_count'] === 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.patch_policies_missing'),
                'detail' => __('command_centre.queue.patch_policies_missing_detail'),
                'url' => EvidenceRecordResource::getUrl(),
                'label' => __('command_centre.queue.view_evidence'),
            ];
        }

        $firmware = is_array($posture['opnsense_firmware'] ?? null) ? $posture['opnsense_firmware'] : null;

        if ($firmware !== null
            && ($firmware['status'] !== 'effective' || (int) ($firmware['upgrade_count'] ?? 0) > 0 || ($firmware['needs_reboot'] ?? false) === true)) {
            $items[] = [
                'severity' => ($firmware['needs_reboot'] ?? false) === true ? 'critical' : 'warning',
                'title' => __('command_centre.queue.opnsense_firmware', [
                    'version' => $firmware['version'] ?? 'unknown',
                ]),
                'detail' => __('command_centre.queue.opnsense_firmware_detail', [
                    'upgrades' => (int) ($firmware['upgrade_count'] ?? 0),
                    'reboot' => ($firmware['needs_reboot'] ?? false) ? 'yes' : 'no',
                ]),
                'url' => NetworkPosture::getUrl(),
                'label' => __('command_centre.queue.view_network_posture'),
            ];
        }

        if (($catalog['configured'] ?? false) === true
            && (($catalog['summary']['owner_percent'] ?? 0) < 100 || ($catalog['summary']['classified_percent'] ?? 0) < 100)) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.catalog_gaps', [
                    'owner' => $catalog['summary']['owner_percent'] ?? 0,
                    'classified' => $catalog['summary']['classified_percent'] ?? 0,
                ]),
                'detail' => __('command_centre.queue.catalog_gaps_detail'),
                'url' => DataPosture::getUrl(),
                'label' => __('command_centre.queue.view_catalog'),
            ];
        }

        if ((int) ($sqlCompliance['summary']['pending'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.sql_review_pending', ['count' => $sqlCompliance['summary']['pending']]),
                'detail' => __('command_centre.queue.sql_review_pending_detail', [
                    'databases' => implode(', ', $sqlCompliance['pending_databases'] ?? []),
                ]),
                'url' => $sqlCompliance['url'],
                'label' => __('command_centre.queue.review_sql'),
            ];
        }

        if ((int) ($sqlCompliance['changed_count'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'info',
                'title' => __('command_centre.queue.sql_review_changed', ['count' => $sqlCompliance['changed_count']]),
                'detail' => __('command_centre.queue.sql_review_changed_detail'),
                'url' => $sqlCompliance['url'],
                'label' => __('command_centre.queue.review_sql'),
            ];
        }

        if ((int) ($sqlCompliance['summary']['stale'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.sql_catalog_stale', ['count' => $sqlCompliance['summary']['stale']]),
                'detail' => __('command_centre.queue.sql_catalog_stale_detail'),
                'url' => $sqlCompliance['url'],
                'label' => __('command_centre.queue.review_sql'),
            ];
        }

        if ((int) ($catalog['inventory']['quality_failed'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.catalog_quality_failed', ['count' => $catalog['inventory']['quality_failed']]),
                'detail' => __('command_centre.queue.catalog_quality_failed_detail', [
                    'tests' => $catalog['inventory']['test_cases'] ?? 0,
                    'rate' => $catalog['inventory']['quality_pass_rate'] ?? '—',
                ]),
                'url' => DataPosture::getUrl(),
                'label' => __('command_centre.queue.view_catalog'),
            ];
        }

        $zeroTrustGaps = (int) ($zeroTrust['services_with_gaps'] ?? 0);
        if ($zeroTrustGaps > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.zero_trust_gaps', ['count' => $zeroTrustGaps]),
                'detail' => __('command_centre.queue.zero_trust_gaps_detail', ['score' => $zeroTrust['score'] ?? 0]),
                'url' => '#cc-zero-trust',
                'label' => __('command_centre.queue.view_zero_trust'),
            ];
        }

        if ((int) ($dlp['unreviewed'] ?? 0) > 0 || (int) ($dlp['critical_high_24h'] ?? 0) > 0) {
            $items[] = [
                'severity' => (int) ($dlp['critical_high_24h'] ?? 0) > 0 ? 'critical' : 'warning',
                'title' => __('command_centre.queue.dlp_review', [
                    'unreviewed' => $dlp['unreviewed'] ?? 0,
                    'critical' => $dlp['critical_high_24h'] ?? 0,
                ]),
                'detail' => __('command_centre.queue.dlp_review_detail'),
                'url' => $dlp['findings_url'] ?? $dlp['quality_url'],
                'label' => $dlp['findings_url'] ? __('command_centre.queue.open_dlp_queue') : __('command_centre.queue.view_dlp_quality'),
            ];
        }

        if ((int) ($dlp['quality']['targets_missed'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => __('command_centre.queue.dlp_quality_gaps', ['count' => $dlp['quality']['targets_missed']]),
                'detail' => __('command_centre.queue.dlp_quality_gaps_detail', [
                    'types' => implode(', ', array_slice($dlp['quality']['above_target'] ?? [], 0, 4)),
                ]),
                'url' => $dlp['quality_url'],
                'label' => __('command_centre.queue.view_dlp_quality'),
            ];
        }

        if ((int) ($dlp['active_policies'] ?? 0) === 0 || (int) ($dlp['overdue_policies'] ?? 0) > 0) {
            $items[] = [
                'severity' => 'warning',
                'title' => (int) ($dlp['active_policies'] ?? 0) === 0
                    ? __('command_centre.queue.dlp_policies_missing')
                    : __('command_centre.queue.dlp_policies_overdue', ['count' => $dlp['overdue_policies'] ?? 0]),
                'detail' => __('command_centre.queue.dlp_policies_detail'),
                'url' => $dlp['policies_url'] ?? $dlp['quality_url'],
                'label' => $dlp['policies_url'] ? __('command_centre.queue.manage_dlp_policies') : __('command_centre.queue.view_dlp_quality'),
            ];
        }

        usort($items, fn (array $a, array $b): int => array_search($a['severity'], ['critical', 'warning', 'info'], true) <=> array_search($b['severity'], ['critical', 'warning', 'info'], true));

        return $items;
    }

    /**
     * Aggregate-only DLP protections and detections. Content, matched values
     * and raw identifiers are never selected or rendered.
     *
     * @return array<string, mixed>
     */
    private function dlp(?User $user): array
    {
        $since = now()->subDay();
        $recent = DlpFinding::query()
            ->where('created_at', '>=', $since)
            ->get(['action', 'severity', 'disposition', 'created_at']);

        $quality = app(DlpQualityMetrics::class)->summary(90);
        $aboveTarget = collect($quality['rows'] ?? [])
            ->where('status', 'above_target')
            ->pluck('label')
            ->values()
            ->all();
        $lastEvent = DlpFinding::query()->max('created_at');
        $isAdmin = $user?->isAdmin() ?? false;

        return [
            'events_24h' => $recent->count(),
            'blocked_24h' => $recent->where('action', 'blocked')->count(),
            'flagged_24h' => $recent->where('action', 'flagged')->count(),
            'critical_high_24h' => $recent->whereIn('severity', ['critical', 'high'])->count(),
            'unreviewed' => DlpFinding::query()->unreviewed()->count(),
            'last_event_at' => is_string($lastEvent) ? CarbonImmutable::parse($lastEvent) : null,
            'active_policies' => DlpPolicy::query()->active()->count(),
            'overdue_policies' => DlpPolicy::query()->active()
                ->whereNotNull('review_due_at')
                ->whereDate('review_due_at', '<', today())
                ->count(),
            'identifier_types' => is_array(config('dlp.identifier_types')) ? count(config('dlp.identifier_types')) : 0,
            'upload_scanning_enabled' => (bool) config('dlp.uploads.enabled', true),
            'presidio_configured' => filled(config('dlp.presidio_url')),
            'quality' => [
                'reviewed' => (int) ($quality['reviewed'] ?? 0),
                'false_positives' => (int) ($quality['false_positives'] ?? 0),
                'rate' => $quality['rate'] ?? null,
                'targets_met' => (int) ($quality['targets_met'] ?? 0),
                'targets_missed' => (int) ($quality['targets_missed'] ?? 0),
                'insufficient' => (int) ($quality['insufficient'] ?? 0),
                'above_target' => $aboveTarget,
            ],
            'quality_url' => DlpQuality::getUrl(),
            'findings_url' => $isAdmin && Route::has('filament.admin.resources.dlp-findings.index')
                ? route('filament.admin.resources.dlp-findings.index')
                : null,
            'policies_url' => $isAdmin && Route::has('filament.admin.resources.dlp-policies.index')
                ? route('filament.admin.resources.dlp-policies.index')
                : null,
        ];
    }

    /**
     * Zero-trust assurance across identity, least-privilege API access, secret
     * management, MFA obligations, transport, telemetry and ownership.
     *
     * @param  array<int, array<string, mixed>>  $services
     * @return array<string, mixed>
     */
    private function zeroTrust(array $services): array
    {
        $dimensionKeys = ['identity', 'scoped_api', 'secrets', 'mfa', 'transport', 'telemetry', 'ownership'];
        $dimensions = [];

        foreach ($dimensionKeys as $key) {
            $dimensions[$key] = [
                'key' => $key,
                'label' => __('command_centre.zero_trust.dimensions.'.$key),
                'passed' => 0,
                'total' => count($services),
                'gaps' => [],
            ];
        }

        $byService = [];
        $servicesWithGaps = 0;
        $fullyCovered = 0;

        foreach ($services as $service) {
            $attributes = is_array($service['zero_trust'] ?? null) ? $service['zero_trust'] : [];
            $identity = (string) ($attributes['identity'] ?? 'local');
            $secretStore = (string) ($attributes['secret_store'] ?? 'external');
            $transport = (string) ($attributes['transport'] ?? 'internal-http');
            $requiresMfa = $this->authorizer->requiresMfaForService($service);
            $telemetryGood = $service['status'] === 'healthy'
                && ! $service['stale']
                && is_string($service['api_target'] ?? null)
                && $service['api_target'] !== '';

            $checks = [
                'identity' => in_array($identity, ['authentik', 'token'], true),
                'scoped_api' => (bool) ($attributes['scoped_api'] ?? false),
                'secrets' => in_array($secretStore, ['openbao', 'internal'], true),
                'mfa' => $requiresMfa || $identity === 'authentik',
                'transport' => $transport === 'verified-tls',
                'telemetry' => $telemetryGood,
                'ownership' => trim((string) ($service['owner_label'] ?? '')) !== '',
            ];

            $missing = [];

            foreach ($checks as $key => $passed) {
                if ($passed) {
                    $dimensions[$key]['passed']++;
                } else {
                    $dimensions[$key]['gaps'][] = $service['label'];
                    $missing[] = __('command_centre.zero_trust.dimensions.'.$key);
                }
            }

            $passedCount = count(array_filter($checks));
            $totalCount = count($checks);
            $byService[$service['key']] = [
                'passed' => $passedCount,
                'total' => $totalCount,
                'missing' => $missing,
            ];

            if ($missing === []) {
                $fullyCovered++;
            } else {
                $servicesWithGaps++;
            }
        }

        $passed = 0;
        $total = count($services) * count($dimensionKeys);

        foreach ($dimensions as &$dimension) {
            $passed += $dimension['passed'];
            $dimension['percent'] = $dimension['total'] > 0
                ? round($dimension['passed'] / $dimension['total'] * 100, 1)
                : null;
            $dimension['gaps'] = array_values($dimension['gaps']);
        }
        unset($dimension);

        return [
            'score' => $total > 0 ? round($passed / $total * 100, 1) : null,
            'passed' => $passed,
            'total' => $total,
            'fully_covered' => $fullyCovered,
            'services_total' => count($services),
            'services_with_gaps' => $servicesWithGaps,
            'dimensions' => array_values($dimensions),
            'by_service' => $byService,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentActions(?User $user): array
    {
        if (! $this->authorizer->can($user, 'view_audit')) {
            return [];
        }

        return CommandCentreAction::query()
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (CommandCentreAction $action): array => [
                'id' => $action->getKey(),
                'action' => $action->action,
                'action_label' => __('command_centre.actions.'.$action->action),
                'service_key' => $action->service_key,
                'outcome' => $action->outcome,
                'detail' => $action->detail,
                'created_at' => $action->created_at,
                'user_id' => $action->user_id,
            ])
            ->all();
    }

    private function serviceTrafficUrl(?string $target): string
    {
        return ApiConversations::getUrl($target !== null && $target !== '' ? ['target' => $target] : []);
    }

    private function openMetadataUrl(): ?string
    {
        $source = EvidenceSource::query()->where('type', EvidenceSourceType::OpenMetadata)->first();
        $configuration = $source?->configuration;
        $baseUrl = is_array($configuration) ? ($configuration['base_url'] ?? null) : null;

        if (! is_string($baseUrl) || trim($baseUrl) === '') {
            return null;
        }

        $ui = (string) preg_replace('#/api(?:/v1)?/?$#i', '', rtrim(trim($baseUrl), '/'));
        $scheme = strtolower((string) parse_url($ui, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && filter_var($ui, FILTER_VALIDATE_URL) !== false ? $ui : null;
    }
}
