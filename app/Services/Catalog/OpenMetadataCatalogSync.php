<?php

namespace App\Services\Catalog;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\DataExposure;
use App\Models\Application;
use App\Models\Asset;
use App\Models\DataAsset;
use App\Models\DataClassification;
use App\Models\EvidenceSource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Mirror the bounded OpenMetadata table metadata into the OpenGRC data-asset
 * register and database-service applications.
 *
 * This is a one-way, read-only projection from OpenMetadata: no tags, owners,
 * glossary terms or other metadata are written back to the catalog, and no
 * sample data, profiling values, table rows or credentials are requested or
 * persisted. Source-managed fields are refreshed on each run; human-entered
 * fields such as record counts, business criticality, regulatory regimes,
 * vendors and risks are preserved.
 */
final class OpenMetadataCatalogSync
{
    public const CODE_PREFIX = 'OM-';

    public const APPLICATION_SOURCE = 'openmetadata';

    private ?PendingRequest $client = null;

    private int $pageSize = 100;

    private int $maxPages = 50;

    /** @var array<int, string> */
    private array $classificationNames = [];

    /** @var array<string, string> */
    private array $tagMap = [];

    /** @var array<int, string> */
    private array $excludeSchemas = [];

    /** @var array<int, string> */
    private array $excludeServices = [];

    /** @var array<string, array<string, mixed>> */
    private array $suggestionRules = [];

    /**
     * @return array<string, mixed>
     */
    public function sync(EvidenceSource $source, bool $dryRun = false): array
    {
        $this->connect($source);

        $services = $this->fetchAll('/v1/services/databaseServices', [
            'fields' => 'owners',
        ]);
        $tables = $this->fetchAll('/v1/tables', [
            'fields' => 'columns,tags,owners,service',
        ]);

        $services = array_values(array_filter(
            $services,
            fn (array $service): bool => ! $this->isExcludedService(
                $this->string($service['name'] ?? null) ?? $this->string($service['fullyQualifiedName'] ?? null)
            )
        ));
        $tables = array_values(array_filter(
            $tables,
            fn (array $table): bool => ! $this->isExcludedTable($table)
                && ! $this->isExcludedService($this->serviceName($table, $this->string($table['fullyQualifiedName'] ?? null) ?? ''))
        ));

        $classifications = $this->classificationIndex();
        $users = $this->userIndex();
        $assets = $this->assetIndex();
        $existingApplications = Application::query()
            ->where('source', self::APPLICATION_SOURCE)
            ->get()
            ->keyBy('external_key');
        $existingDataAssets = DataAsset::query()
            ->where('code', 'like', self::CODE_PREFIX.'%')
            ->get()
            ->keyBy('code');

        $result = [
            'source' => $source->name,
            'tables_seen' => count($tables),
            'services_seen' => count($services),
            'data_assets' => [
                'created' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'deactivated' => 0,
            ],
            'applications' => [
                'created' => 0,
                'updated' => 0,
                'unchanged' => 0,
            ],
            'classified' => 0,
            'unclassified' => 0,
            'owners_matched' => 0,
            'owners_unmatched' => 0,
            'linked_assets' => 0,
            'linked_applications' => 0,
            'unresolved_owner_names' => [],
            'dry_run' => $dryRun,
        ];

        $work = function () use (
            $services,
            $tables,
            $classifications,
            $users,
            $assets,
            $existingApplications,
            $existingDataAssets,
            $dryRun,
            &$result,
        ): void {
            $now = CarbonImmutable::now();
            $serviceApplications = [];
            $serviceHosts = [];

            foreach ($services as $service) {
                if (! is_array($service)) {
                    continue;
                }

                $name = $this->string($service['name'] ?? null)
                    ?? $this->string($service['displayName'] ?? null)
                    ?? $this->string($service['fullyQualifiedName'] ?? null);

                if ($name === null) {
                    continue;
                }

                $fqn = $this->string($service['fullyQualifiedName'] ?? null) ?? $name;
                $externalKey = 'openmetadata:service:'.$fqn;
                $displayName = $this->string($service['displayName'] ?? null) ?? $name;
                $description = $this->string($service['description'] ?? null);
                $serviceType = $this->string($service['serviceType'] ?? null);
                $hostPort = data_get($service, 'connection.config.hostPort');
                $host = is_string($hostPort) ? $this->hostPart($hostPort) : null;
                $database = data_get($service, 'connection.config.database');
                $ownerId = $this->ownerId($service['owners'] ?? null, $users);
                $assetId = $this->matchAsset($name, $host, $assets);
                $fallbackDescription = trim(sprintf(
                    'Database service %s%s synced from OpenMetadata.',
                    $name,
                    $serviceType !== null ? ' ('.$serviceType.')' : '',
                ));
                $notes = 'Synced from OpenMetadata database service'
                    .($serviceType !== null ? '; type: '.$serviceType : '')
                    .($hostPort !== null ? '; host: '.$hostPort : '')
                    .(is_string($database) && $database !== '' ? '; database: '.$database : '')
                    .'.';

                $application = $existingApplications->get($externalKey);
                $created = $application === null;

                if ($created) {
                    $application = new Application;
                    $application->fill([
                        'name' => $displayName,
                        'source' => self::APPLICATION_SOURCE,
                        'external_key' => $externalKey,
                        'type' => ApplicationType::SERVER,
                        'status' => ApplicationStatus::DISCOVERED,
                        'description' => $description ?? $fallbackDescription,
                        'notes' => $notes,
                        'owner_id' => $ownerId,
                        'discovered_at' => $now,
                        'last_seen_at' => $now,
                    ]);
                } else {
                    $updates = [];

                    if ($description !== null && ($application->description === null || trim((string) $application->description) === '')) {
                        $updates['description'] = $description;
                    }

                    if ($ownerId !== null && $application->owner_id === null) {
                        $updates['owner_id'] = $ownerId;
                    }

                    if ($application->notes === null || trim((string) $application->notes) === '') {
                        $updates['notes'] = $notes;
                    }

                    if ($application->discovered_at === null) {
                        $updates['discovered_at'] = $now;
                    }

                    $application->fill($updates);
                    $changed = $application->isDirty();
                    $application->last_seen_at = $now;

                    if ($changed) {
                        $result['applications']['updated']++;
                    } else {
                        $result['applications']['unchanged']++;
                    }
                }

                if ($created) {
                    $result['applications']['created']++;

                    if (! $dryRun) {
                        $application->save();
                    }
                } elseif ($application->isDirty() && ! $dryRun) {
                    $application->save();
                }

                if (! $dryRun && $assetId !== null && $application->exists) {
                    $application->assets()->syncWithoutDetaching([
                        $assetId => [
                            'first_seen_at' => $now,
                            'last_seen_at' => $now,
                        ],
                    ]);
                }

                $serviceHosts[$fqn] = $host;
                $serviceHosts[$name] = $host;

                if ($application->exists) {
                    $serviceApplications[$fqn] = (int) $application->getKey();
                    $serviceApplications[$name] = (int) $application->getKey();
                }

                if ($created) {
                    $existingApplications->put($externalKey, $application);
                }
            }

            $seenCodes = [];

            foreach ($tables as $table) {
                if (! is_array($table)) {
                    continue;
                }

                $fqn = $this->string($table['fullyQualifiedName'] ?? null);
                $name = $this->string($table['name'] ?? null);

                if ($fqn === null || $name === null || $this->isExcludedTable($table)) {
                    continue;
                }

                $code = $this->codeFor($fqn);
                $seenCodes[$code] = true;
                $serviceName = $this->serviceName($table, $fqn);
                $description = $this->string($table['description'] ?? null);
                $ownerId = $this->ownerId($table['owners'] ?? null, $users);

                if ($ownerId !== null) {
                    $result['owners_matched']++;
                } else {
                    $result['owners_unmatched']++;

                    foreach ($this->ownerNames($table['owners'] ?? null) as $ownerName) {
                        if (! in_array($ownerName, $result['unresolved_owner_names'], true) && count($result['unresolved_owner_names']) < 10) {
                            $result['unresolved_owner_names'][] = $ownerName;
                        }
                    }
                }

                [$classificationId, $sensitivity, $dataTypes, $classificationSource] = $this->classificationForTable(
                    $table,
                    $classifications,
                );

                if ($classificationId !== null) {
                    $result['classified']++;
                } else {
                    $result['unclassified']++;
                }

                $applicationId = $serviceName !== null
                    ? ($serviceApplications[$serviceName] ?? null)
                    : null;
                $serviceHost = $serviceName !== null ? ($serviceHosts[$serviceName] ?? null) : null;
                $assetId = $serviceName !== null
                    ? $this->matchAsset($serviceName, $serviceHost, $assets)
                    : null;
                $assetId ??= $this->matchAssetByTableHost($table, $assets);

                if ($assetId !== null) {
                    $result['linked_assets']++;
                }

                if ($applicationId !== null) {
                    $result['linked_applications']++;
                }

                $existing = $existingDataAssets->get($code);

                if ($existing === null) {
                    $dataAsset = new DataAsset;
                    $dataAsset->fill([
                        'code' => $code,
                        'name' => $fqn,
                        'description' => $description,
                        'owner_id' => $ownerId,
                        'asset_id' => $assetId,
                        'application_id' => $applicationId,
                        'classification_id' => $classificationId,
                        'classification_source' => $classificationSource,
                        'classification_status' => $classificationId !== null ? 'suggested' : null,
                        'sensitivity' => $sensitivity,
                        'data_types' => $dataTypes,
                        'exposure' => DataExposure::UNKNOWN,
                        'is_active' => true,
                    ]);

                    if (! $dryRun) {
                        $dataAsset->save();
                    }

                    $existingDataAssets->put($code, $dataAsset);
                    $result['data_assets']['created']++;
                } else {
                    $fill = [
                        'name' => $fqn,
                        'description' => $description ?? $existing->description,
                        'owner_id' => $ownerId ?? $existing->owner_id,
                        'application_id' => $applicationId ?? $existing->application_id,
                        'asset_id' => $assetId ?? $existing->asset_id,
                        'is_active' => true,
                    ];

                    // A human-confirmed classification is authoritative. The
                    // catalog refresh may suggest a label, but it never silently
                    // overwrites a reviewer's decision.
                    if ($existing->classification_status !== DataAsset::CLASSIFICATION_CONFIRMED) {
                        $fill['classification_id'] = $classificationId;
                        $fill['classification_source'] = $classificationSource;
                        $fill['classification_status'] = $classificationId !== null
                            ? DataAsset::CLASSIFICATION_SUGGESTED
                            : null;
                        $fill['sensitivity'] = $sensitivity;
                        $fill['data_types'] = $dataTypes;
                    }

                    $existing->fill($fill);

                    if ($existing->isDirty()) {
                        if (! $dryRun) {
                            $existing->save();
                        }

                        $result['data_assets']['updated']++;
                    } else {
                        $result['data_assets']['unchanged']++;
                    }
                }
            }

            foreach ($existingDataAssets as $code => $dataAsset) {
                if (isset($seenCodes[$code]) || ! $dataAsset->is_active) {
                    continue;
                }

                $dataAsset->is_active = false;

                if (! $dryRun) {
                    $dataAsset->save();
                }

                $result['data_assets']['deactivated']++;
            }
        };

        if ($dryRun) {
            $work();
        } else {
            DB::transaction($work);
        }

        $result['unresolved_owner_names'] = array_values($result['unresolved_owner_names']);

        return $result;
    }

    private function connect(EvidenceSource $source): void
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $baseUrl = $configuration['base_url'] ?? null;
        $token = $configuration['token'] ?? null;

        if (! is_string($baseUrl) || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('The OpenMetadata source needs a valid API base URL.');
        }

        if (! in_array(parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('The OpenMetadata base URL must use http or https.');
        }

        if (! is_string($token) || trim($token) === '') {
            throw new InvalidArgumentException('The OpenMetadata source needs a read-only bot token.');
        }

        $this->pageSize = max(1, min(500, (int) config('openmetadata.page_size', 100)));
        $this->maxPages = max(1, (int) config('openmetadata.max_pages', 50));
        $this->classificationNames = array_values(array_filter(array_map(
            fn (mixed $name): string => strtolower(trim((string) $name)),
            (array) config('openmetadata.classification_names', ['PII']),
        )));
        $this->tagMap = [];

        foreach ((array) config('openmetadata.tag_map', []) as $tag => $code) {
            if (is_string($tag) && is_string($code) && $tag !== '' && $code !== '') {
                $this->tagMap[$tag] = $code;
            }
        }

        $excluded = config('openmetadata.exclude_schemas', []);
        $this->excludeSchemas = is_array($excluded)
            ? array_values(array_filter(array_map(
                fn (mixed $schema): string => strtolower(trim((string) $schema)),
                $excluded,
            )))
            : [];

        $excludedServices = config('openmetadata.exclude_services', []);
        $this->excludeServices = is_array($excludedServices)
            ? array_values(array_filter(array_map(
                fn (mixed $service): string => strtolower(trim((string) $service)),
                $excludedServices,
            )))
            : [];

        $rules = config('openmetadata.suggestion_rules', []);
        $this->suggestionRules = is_array($rules) ? $rules : [];

        $this->client = Http::grcReadOnly(
            $this->apiRoot($baseUrl),
            trim($token),
            [],
            $this->caBundle($configuration),
        )
            ->acceptJson()
            ->timeout(max(1, min(120, (int) ($configuration['timeout'] ?? 15))))
            ->connectTimeout(5);
    }

    /**
     * @param  array<string, string|int>  $query
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $path, array $query = []): array
    {
        $after = null;
        $pages = 0;
        $seen = 0;
        $total = null;
        $rows = [];

        while (true) {
            if ($pages >= $this->maxPages) {
                throw new RuntimeException(
                    'OpenMetadata returned more rows than the sync may page through. '
                    .'Raise OPENMETADATA_MAX_PAGES before enabling this sync.'
                );
            }

            $requestQuery = $query + ['limit' => $this->pageSize];

            if ($after !== null) {
                $requestQuery['after'] = $after;
            }

            $response = $this->client()->get($path, $requestQuery);
            $response->throw();
            $payload = $response->json();

            if (! is_array($payload)) {
                throw new InvalidArgumentException("OpenMetadata returned a non-object payload for {$path}.");
            }

            $items = $payload['data'] ?? null;

            if (! is_array($items)) {
                throw new InvalidArgumentException("OpenMetadata returned no data list for {$path}.");
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    $seen++;
                    $rows[] = $item;
                }
            }

            $pages++;
            $paging = is_array($payload['paging'] ?? null) ? $payload['paging'] : [];
            $total = is_numeric($paging['total'] ?? null) ? (int) $paging['total'] : null;
            $after = is_string($paging['after'] ?? null) && $paging['after'] !== ''
                ? $paging['after']
                : null;

            if ($after === null) {
                break;
            }
        }

        if ($total !== null && $seen < $total) {
            throw new RuntimeException(sprintf(
                'OpenMetadata reports %d rows for %s but the sync read %d.',
                $total,
                $path,
                $seen,
            ));
        }

        return $rows;
    }

    private function client(): PendingRequest
    {
        if ($this->client === null) {
            throw new RuntimeException('The OpenMetadata client is not configured.');
        }

        return $this->client;
    }

    /**
     * @return array<string, array{id: int, level: string}>
     */
    private function classificationIndex(): array
    {
        $codes = array_values(array_unique(array_values($this->tagMap)));

        if ($codes === []) {
            return [];
        }

        $index = [];

        foreach (DataClassification::query()->whereIn('code', $codes)->get(['id', 'code', 'level']) as $classification) {
            $index[(string) $classification->code] = [
                'id' => (int) $classification->getKey(),
                'level' => strtolower((string) $classification->level),
            ];
        }

        return $index;
    }

    /**
     * @return array<string, int>
     */
    private function userIndex(): array
    {
        $index = [];

        foreach (User::query()->get(['id', 'name', 'email']) as $user) {
            $keys = [
                strtolower(trim((string) $user->name)),
                strtolower(trim((string) $user->email)),
            ];
            $email = strtolower(trim((string) $user->email));

            if (str_contains($email, '@')) {
                $keys[] = explode('@', $email, 2)[0];
            }

            foreach ($keys as $key) {
                if ($key !== '' && ! isset($index[$key])) {
                    $index[$key] = (int) $user->getKey();
                }
            }
        }

        return $index;
    }

    /**
     * @return array<string, int>
     */
    private function assetIndex(): array
    {
        $index = [];

        foreach (Asset::query()->get(['id', 'asset_tag', 'name', 'hostname', 'ip_address']) as $asset) {
            foreach (['ip_address', 'hostname', 'name', 'asset_tag'] as $field) {
                $value = strtolower(trim((string) $asset->{$field}));

                if ($value !== '' && ! isset($index[$value])) {
                    $index[$value] = (int) $asset->getKey();
                }
            }
        }

        return $index;
    }

    /**
     * @param  array<string, int>  $assets
     */
    private function matchAsset(string $serviceName, ?string $host, array $assets): ?int
    {
        $host = strtolower(trim((string) $host));

        if ($host !== '' && isset($assets[$host])) {
            return $assets[$host];
        }

        $service = strtolower($serviceName);

        if (str_contains($service, 'openmetadata')) {
            foreach ($assets as $key => $assetId) {
                if (str_contains($key, 'openmetadata')) {
                    return $assetId;
                }
            }
        }

        if (str_contains($service, 'opencyberrange')) {
            foreach ($assets as $key => $assetId) {
                if (str_contains($key, 'opencyberrange')) {
                    return $assetId;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $table
     * @param  array<string, int>  $assets
     */
    private function matchAssetByTableHost(array $table, array $assets): ?int
    {
        $service = is_array($table['service'] ?? null) ? $table['service'] : [];
        $serviceName = $this->string($service['name'] ?? null);

        if ($serviceName === null) {
            return null;
        }

        return $this->matchAsset($serviceName, null, $assets);
    }

    /**
     * @param  array<string, int>  $users
     */
    private function ownerId(mixed $owners, array $users): ?int
    {
        if (! is_array($owners)) {
            return null;
        }

        foreach ($owners as $owner) {
            if (! is_array($owner)) {
                continue;
            }

            foreach (['name', 'displayName', 'fullyQualifiedName'] as $field) {
                $value = strtolower(trim((string) ($owner[$field] ?? '')));

                if ($value !== '' && isset($users[$value])) {
                    return $users[$value];
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function ownerNames(mixed $owners): array
    {
        if (! is_array($owners)) {
            return [];
        }

        $names = [];

        foreach ($owners as $owner) {
            if (! is_array($owner)) {
                continue;
            }

            $name = $this->string($owner['displayName'] ?? null)
                ?? $this->string($owner['name'] ?? null)
                ?? $this->string($owner['fullyQualifiedName'] ?? null);

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $table
     * @param  array<string, array{id: int, level: string}>  $classifications
     * @return array{0: int|null, 1: int|null, 2: list<string>|null, 3: string|null}
     */
    private function classificationForTable(array $table, array $classifications): array
    {
        $tags = $this->classificationTags($table);
        $codes = [];
        $maxSensitivity = null;
        $bestCode = null;
        $bestTag = null;

        foreach ($tags as $tag) {
            $code = $this->tagMap[$tag] ?? null;

            if ($code === null || ! isset($classifications[$code])) {
                continue;
            }

            $codes[$code] = true;
            $rule = $this->suggestionRules[$tag] ?? null;
            $ruleSensitivity = is_array($rule) && is_numeric($rule['sensitivity'] ?? null)
                ? (int) $rule['sensitivity']
                : null;
            $levelSensitivity = match ($classifications[$code]['level']) {
                'restricted' => 4,
                'confidential' => 3,
                'internal' => 2,
                'public' => 1,
                default => null,
            };
            $tagSensitivity = $ruleSensitivity ?? match ($tag) {
                'PII.Sensitive' => 4,
                'PII.NonSensitive' => 3,
                'PII.None' => 2,
                default => $levelSensitivity,
            };

            if ($tagSensitivity !== null && ($maxSensitivity === null || $tagSensitivity > $maxSensitivity)) {
                $maxSensitivity = $tagSensitivity;
                $bestCode = $code;
                $bestTag = $tag;
            }
        }

        $codes = array_keys($codes);

        if ($codes === [] || $bestCode === null) {
            return [null, null, null, null];
        }

        $classificationId = $classifications[$bestCode]['id'];
        $dataTypes = [];

        foreach ($codes as $code) {
            $dataType = match ($code) {
                'personal_information', 'pii', 'student_records' => 'pii',
                'phi', 'clinical_records', 'health_research' => 'phi',
                'cardholder_data' => 'pci',
                'financial_records', 'kyc_records' => 'financial',
                'secret_material' => 'credentials',
                'source_code' => 'source_code',
                default => null,
            };

            if ($dataType !== null) {
                $dataTypes[$dataType] = true;
            }
        }

        $dataTypes = array_keys($dataTypes);
        sort($dataTypes);

        return [$classificationId, $maxSensitivity, $dataTypes === [] ? null : $dataTypes, $bestTag];
    }

    private function isExcludedService(?string $service): bool
    {
        if ($service === null || trim($service) === '') {
            return false;
        }

        $candidates = [
            strtolower(trim($service)),
            strtolower(trim(explode('.', $service)[0] ?? $service)),
        ];

        foreach ($candidates as $candidate) {
            if (in_array($candidate, $this->excludeServices, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $table
     */
    private function isExcludedTable(array $table): bool
    {
        $schema = is_array($table['databaseSchema'] ?? null) ? ($table['databaseSchema']['name'] ?? null) : null;

        if (! is_string($schema) || trim($schema) === '') {
            $fqn = $this->string($table['fullyQualifiedName'] ?? null);
            $parts = $fqn !== null ? array_values(array_filter(explode('.', $fqn), fn (string $part): bool => $part !== '')) : [];
            $schema = count($parts) >= 4 ? $parts[2] : (count($parts) === 3 ? $parts[1] : null);
        }

        return is_string($schema)
            && in_array(strtolower(trim($schema)), $this->excludeSchemas, true);
    }

    /**
     * @param  array<string, mixed>  $table
     * @return list<string>
     */
    private function classificationTags(array $table): array
    {
        $values = [];

        foreach ($this->tagFqns($table['tags'] ?? null) as $tag) {
            $values[$tag] = true;
        }

        foreach ((array) ($table['columns'] ?? []) as $column) {
            if (! is_array($column)) {
                continue;
            }

            foreach ($this->tagFqns($column['tags'] ?? null) as $tag) {
                $values[$tag] = true;
            }
        }

        return array_values(array_filter(
            array_keys($values),
            fn (string $tag): bool => in_array(strtolower(explode('.', $tag, 2)[0]), $this->classificationNames, true),
        ));
    }

    /**
     * @return list<string>
     */
    private function tagFqns(mixed $tags): array
    {
        if (! is_array($tags)) {
            return [];
        }

        $values = [];

        foreach ($tags as $tag) {
            $fqn = is_string($tag)
                ? $tag
                : (is_array($tag) ? ($this->string($tag['tagFQN'] ?? null) ?? $this->string($tag['fullyQualifiedName'] ?? null)) : null);

            if ($fqn !== null) {
                $values[$fqn] = true;
            }
        }

        return array_keys($values);
    }

    /**
     * @param  array<string, mixed>  $table
     */
    private function serviceName(array $table, string $fqn): ?string
    {
        $service = is_array($table['service'] ?? null) ? $table['service'] : [];
        $name = $this->string($service['name'] ?? null)
            ?? $this->string($service['fullyQualifiedName'] ?? null);

        if ($name !== null) {
            return $name;
        }

        $parts = explode('.', $fqn);

        return $parts[0] !== '' ? $parts[0] : null;
    }

    private function codeFor(string $fqn): string
    {
        $slug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $fqn) ?? '');
        $slug = rtrim(substr(trim($slug, '-'), 0, 20), '-');
        $hash = strtoupper(substr(hash('sha256', $fqn), 0, 8));

        return self::CODE_PREFIX.$slug.'-'.$hash;
    }

    private function hostPart(string $hostPort): ?string
    {
        $host = trim((string) preg_replace('/:\d+$/', '', trim($hostPort)));

        return $host !== '' ? $host : null;
    }

    /**
     * @param  array<string, mixed>  $configuration
     */
    private function caBundle(array $configuration): ?string
    {
        $path = $configuration['ca_bundle'] ?? null;

        if ($path === null || $path === '') {
            return null;
        }

        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException(
                'The OpenMetadata CA bundle must be a readable PEM file on the OpenGRC host.'
            );
        }

        return $path;
    }

    private function apiRoot(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');

        return preg_replace('#/v1$#', '', $baseUrl) ?? $baseUrl;
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
