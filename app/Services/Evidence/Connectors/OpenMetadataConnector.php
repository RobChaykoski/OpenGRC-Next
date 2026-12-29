<?php

namespace App\Services\Evidence\Connectors;

use App\Contracts\EvidenceConnector;
use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * OpenMetadata catalog governance connector (ADR 0020).
 *
 * The catalog owns data assets, owners, tags and lineage. OpenGRC reads a
 * bounded, metadata-only slice and turns it into coverage evidence per catalog
 * service. It never requests sample data, profiling values or table rows, and
 * it never writes to the catalog.
 *
 * A table counts as classified when the table or any column carries a tag in
 * one of the configured classification namespaces. Unknown tags are counted by
 * FQN but are never guessed into an OpenGRC classification code.
 */
class OpenMetadataConnector implements EvidenceConnector
{
    public const EVIDENCE_TYPE = 'catalog-governance';

    public const INVENTORY_EVIDENCE_TYPE = 'catalog-inventory';

    public const DATABASE_EVIDENCE_TYPE = 'catalog-database';

    public const TABLES_PATH = '/v1/tables';

    protected ?PendingRequest $client = null;

    protected int $pageSize = 100;

    protected int $maxPages = 50;

    /** @var array<int, string> */
    protected array $classificationNames = [];

    /** @var array<string, string> */
    protected array $tagMap = [];

    public function type(): EvidenceSourceType
    {
        return EvidenceSourceType::OpenMetadata;
    }

    public function collect(EvidenceSource $source): iterable
    {
        $this->connect($source);

        $capturedAt = CarbonImmutable::now()->utc();
        $groups = [];
        $databaseGroups = [];

        foreach ($this->paginate(self::TABLES_PATH, [
            'fields' => 'columns,tags,owners,service,domains',
        ]) as $table) {
            $service = $this->serviceKey($table);

            $groups[$service] ??= [
                'name' => $service,
                'type' => $this->serviceType($table),
                'tables' => 0,
                'columns' => 0,
                'owned' => 0,
                'classified' => 0,
                'sensitive' => 0,
                'owners' => [],
                'tags' => [],
                'mapped' => [],
            ];

            $groups[$service]['tables']++;
            $groups[$service]['columns'] += $this->columnCount($table);

            if ($this->hasOwner($table)) {
                $groups[$service]['owned']++;

                foreach ($this->ownerNames($table) as $ownerName) {
                    if (count($groups[$service]['owners']) < 5 && ! in_array($ownerName, $groups[$service]['owners'], true)) {
                        $groups[$service]['owners'][] = $ownerName;
                    }
                }
            }

            $tags = $this->classificationTags($table);
            $isClassified = $tags !== [];
            $isSensitive = false;

            foreach ($tags as $tag) {
                $groups[$service]['tags'][$tag] = ($groups[$service]['tags'][$tag] ?? 0) + 1;

                $mapped = $this->tagMap[$tag] ?? null;

                if ($mapped === 'non_sensitive') {
                    $groups[$service]['mapped'][$mapped] = ($groups[$service]['mapped'][$mapped] ?? 0) + 1;

                    continue;
                }

                $isSensitive = true;

                if ($mapped !== null) {
                    $groups[$service]['mapped'][$mapped] = ($groups[$service]['mapped'][$mapped] ?? 0) + 1;
                }
            }

            if ($isClassified) {
                $groups[$service]['classified']++;
            }

            if ($isSensitive) {
                $groups[$service]['sensitive']++;
            }

            $database = $this->databaseName($table);

            if ($database !== null) {
                $schema = $this->schemaName($table);
                $databaseKey = $service."\0".$database;

                $databaseGroups[$databaseKey] ??= [
                    'service' => $service,
                    'database' => $database,
                    'schemas' => [],
                    'tables' => 0,
                    'columns' => 0,
                    'owned' => 0,
                    'classified' => 0,
                    'sensitive' => 0,
                    'owners' => [],
                    'ownerKeys' => [],
                    'tags' => [],
                    'mapped' => [],
                ];

                if ($schema !== null) {
                    $databaseGroups[$databaseKey]['schemas'][$schema] = true;
                }

                $databaseGroups[$databaseKey]['tables']++;
                $databaseGroups[$databaseKey]['columns'] += $this->columnCount($table);

                if ($this->hasOwner($table)) {
                    $databaseGroups[$databaseKey]['owned']++;

                    foreach ($this->ownerNames($table) as $ownerName) {
                        if (count($databaseGroups[$databaseKey]['owners']) < 5 && ! in_array($ownerName, $databaseGroups[$databaseKey]['owners'], true)) {
                            $databaseGroups[$databaseKey]['owners'][] = $ownerName;
                        }
                    }

                    foreach ($this->ownerKeys($table) as $ownerKey) {
                        if (count($databaseGroups[$databaseKey]['ownerKeys']) < 20 && ! in_array($ownerKey, $databaseGroups[$databaseKey]['ownerKeys'], true)) {
                            $databaseGroups[$databaseKey]['ownerKeys'][] = $ownerKey;
                        }
                    }
                }

                $databaseClassified = $tags !== [];
                $databaseSensitive = false;

                foreach ($tags as $tag) {
                    $databaseGroups[$databaseKey]['tags'][$tag] = ($databaseGroups[$databaseKey]['tags'][$tag] ?? 0) + 1;

                    $mapped = $this->tagMap[$tag] ?? null;

                    if ($mapped === 'non_sensitive') {
                        $databaseGroups[$databaseKey]['mapped'][$mapped] = ($databaseGroups[$databaseKey]['mapped'][$mapped] ?? 0) + 1;

                        continue;
                    }

                    $databaseSensitive = true;

                    if ($mapped !== null) {
                        $databaseGroups[$databaseKey]['mapped'][$mapped] = ($databaseGroups[$databaseKey]['mapped'][$mapped] ?? 0) + 1;
                    }
                }

                if ($databaseClassified) {
                    $databaseGroups[$databaseKey]['classified']++;
                }

                if ($databaseSensitive) {
                    $databaseGroups[$databaseKey]['sensitive']++;
                }
            }
        }

        if ($groups === []) {
            yield new NormalisedEvidence(
                externalId: 'openmetadata:catalog',
                evidenceType: self::EVIDENCE_TYPE,
                status: ControlStatus::Unknown,
                collectedAt: $capturedAt,
                payload: [
                    'source' => 'openmetadata',
                    'reason' => 'no_tables',
                    'tableCount' => 0,
                    'classificationNamespaces' => $this->classificationNames,
                    'capturedAt' => $capturedAt->toIso8601ZuluString(),
                ],
                controlIdentifier: $this->controlIdentifier($source),
            );

            return;
        }

        foreach ($groups as $group) {
            $tables = $group['tables'];
            $owned = $group['owned'];
            $classified = $group['classified'];

            $status = match (true) {
                $tables === 0 => ControlStatus::Unknown,
                $owned < $tables || $classified < $tables => ControlStatus::Failed,
                default => ControlStatus::Effective,
            };

            yield new NormalisedEvidence(
                externalId: 'openmetadata:catalog:'.$group['name'],
                evidenceType: self::EVIDENCE_TYPE,
                status: $status,
                collectedAt: $capturedAt,
                payload: [
                    'source' => 'openmetadata',
                    'service' => [
                        'name' => $group['name'],
                        'type' => $group['type'],
                    ],
                    'tableCount' => $tables,
                    'columnCount' => $group['columns'],
                    'ownedTableCount' => $owned,
                    'classifiedTableCount' => $classified,
                    'sensitiveTableCount' => (int) ($group['sensitive'] ?? 0),
                    'owners' => array_values((array) ($group['owners'] ?? [])),
                    'unownedTableCount' => $tables - $owned,
                    'unclassifiedTableCount' => $tables - $classified,
                    'ownerCoveragePercent' => $this->percent($owned, $tables),
                    'classificationCoveragePercent' => $this->percent($classified, $tables),
                    'classificationNamespaces' => $this->classificationNames,
                    'classificationTags' => $this->topTags($group['tags']),
                    'mappedClassifications' => $group['mapped'],
                    'paginationComplete' => true,
                    'capturedAt' => $capturedAt->toIso8601ZuluString(),
                ],
                controlIdentifier: $this->controlIdentifier($source),
            );
        }

        foreach ($databaseGroups as $database) {
            yield $this->databaseGovernanceEvidence($source, $capturedAt, $database);
        }

        if (config('openmetadata.collect_inventory', true)) {
            yield $this->inventoryEvidence($source, $capturedAt, $groups);
        }
    }

    /**
     * Per-database metadata aggregate. This is the smallest useful unit for a
     * compliance review: database-level counts, ownership and classification
     * tags, never table names, column values or sample rows.
     *
     * @param  array<string, mixed>  $database
     */
    protected function databaseGovernanceEvidence(EvidenceSource $source, CarbonImmutable $capturedAt, array $database): NormalisedEvidence
    {
        $tables = (int) $database['tables'];
        $owned = (int) $database['owned'];
        $classified = (int) $database['classified'];

        $status = match (true) {
            $tables === 0 => ControlStatus::Unknown,
            $owned < $tables || $classified < $tables => ControlStatus::Failed,
            default => ControlStatus::Effective,
        };

        /** @var array<string, int> $tags */
        $tags = is_array($database['tags'] ?? null) ? $database['tags'] : [];
        /** @var array<string, int> $mapped */
        $mapped = is_array($database['mapped'] ?? null) ? $database['mapped'] : [];
        /** @var array<string, bool> $schemas */
        $schemas = is_array($database['schemas'] ?? null) ? $database['schemas'] : [];

        $service = (string) $database['service'];
        $name = (string) $database['database'];

        return new NormalisedEvidence(
            externalId: 'openmetadata:database:'.$service.'.'.$name,
            evidenceType: self::DATABASE_EVIDENCE_TYPE,
            status: $status,
            collectedAt: $capturedAt,
            payload: [
                'source' => 'openmetadata',
                'service' => ['name' => $service],
                'database' => ['name' => $name],
                'schemaCount' => count($schemas),
                'tableCount' => $tables,
                'columnCount' => (int) $database['columns'],
                'ownedTableCount' => $owned,
                'classifiedTableCount' => $classified,
                'sensitiveTableCount' => (int) ($database['sensitive'] ?? 0),
                'owners' => array_values((array) ($database['owners'] ?? [])),
                'ownerKeys' => array_values((array) ($database['ownerKeys'] ?? [])),
                'unownedTableCount' => $tables - $owned,
                'unclassifiedTableCount' => $tables - $classified,
                'ownerCoveragePercent' => $this->percent($owned, $tables),
                'classificationCoveragePercent' => $this->percent($classified, $tables),
                'classificationNamespaces' => $this->classificationNames,
                'classificationTags' => $this->topTags($tags),
                'mappedClassifications' => $mapped,
                'paginationComplete' => true,
                'capturedAt' => $capturedAt->toIso8601ZuluString(),
            ],
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    /**
     * Consolidate a bounded inventory of catalog entities across OpenMetadata
     * services: database services, databases, schemas, pipelines, dashboards,
     * topics, ML models, domains and glossaries. Metadata only; no sample data.
     *
     * @param  array<string, array<string, mixed>>  $groups
     */
    protected function inventoryEvidence(EvidenceSource $source, CarbonImmutable $capturedAt, array $groups): NormalisedEvidence
    {
        $endpoints = [
            'databaseServices' => ['/v1/services/databaseServices', 'services', ['name', 'serviceType', 'fullyQualifiedName']],
            'databases' => ['/v1/databases', 'databases', ['name', 'fullyQualifiedName']],
            'schemas' => ['/v1/databaseSchemas', 'schemas', ['name', 'fullyQualifiedName']],
            'pipelines' => ['/v1/pipelines', 'pipelines', ['name', 'fullyQualifiedName']],
            'dashboards' => ['/v1/dashboards', 'dashboards', ['name', 'fullyQualifiedName']],
            'topics' => ['/v1/topics', 'topics', ['name', 'fullyQualifiedName']],
            'mlModels' => ['/v1/mlmodels', 'mlModels', ['name', 'fullyQualifiedName']],
            'domains' => ['/v1/domains', 'domains', ['name', 'fullyQualifiedName']],
            'glossaries' => ['/v1/glossaries', 'glossaries', ['name', 'fullyQualifiedName']],
        ];

        $counts = [
            'databaseServices' => 0,
            'databases' => 0,
            'schemas' => 0,
            'tables' => array_sum(array_column($groups, 'tables')),
            'columns' => array_sum(array_column($groups, 'columns')),
            'pipelines' => 0,
            'dashboards' => 0,
            'topics' => 0,
            'mlModels' => 0,
            'domains' => 0,
            'glossaries' => 0,
            'testCases' => 0,
        ];
        $entities = [];
        $errors = [];

        foreach ($endpoints as $key => [$path, $listKey, $fields]) {
            try {
                $items = [];

                foreach ($this->paginate($path) as $item) {
                    $record = [];

                    foreach ($fields as $field) {
                        $value = $item[$field] ?? null;
                        if (is_string($value) && $value !== '') {
                            $record[$field] = $value;
                        }
                    }

                    if ($key === 'databases' || $key === 'schemas') {
                        $service = is_array($item['service'] ?? null) ? ($item['service']['name'] ?? null) : null;
                        $database = is_array($item['database'] ?? null) ? ($item['database']['name'] ?? null) : null;
                        if (is_string($service) && $service !== '') {
                            $record['service'] = $service;
                        }
                        if (is_string($database) && $database !== '') {
                            $record['database'] = $database;
                        }
                    }

                    if ($record !== []) {
                        $items[] = $record;
                    }
                }

                $counts[$key] = count($items);
                $entities[$listKey] = array_slice($items, 0, 100);
            } catch (\Throwable $exception) {
                $errors[$key] = mb_substr($exception->getMessage(), 0, 160);
            }
        }

        $qualityStatuses = [
            'success' => 0,
            'failed' => 0,
            'aborted' => 0,
            'queued' => 0,
            'other' => 0,
        ];
        $qualityDimensions = [];

        try {
            $cases = [];

            foreach ($this->paginate('/v1/dataQuality/testCases') as $item) {
                $counts['testCases']++;
                $status = $this->string($item['testCaseStatus'] ?? null) ?? 'Unknown';
                $bucket = match ($status) {
                    'Success' => 'success',
                    'Failed' => 'failed',
                    'Aborted' => 'aborted',
                    'Queued' => 'queued',
                    default => 'other',
                };
                $qualityStatuses[$bucket]++;

                $dimension = is_array($item['dataQualityDimension'] ?? null)
                    ? $this->string($item['dataQualityDimension']['name'] ?? null)
                    : $this->string($item['dataQualityDimension'] ?? null);

                if ($dimension !== null) {
                    $qualityDimensions[$dimension] = ($qualityDimensions[$dimension] ?? 0) + 1;
                }

                if (count($cases) < 100) {
                    $record = [];

                    foreach (['name', 'displayName', 'fullyQualifiedName', 'testCaseStatus', 'entityFQN'] as $field) {
                        $value = $this->string($item[$field] ?? null);

                        if ($value !== null) {
                            $record[$field] = $value;
                        }
                    }

                    if ($dimension !== null) {
                        $record['dimension'] = $dimension;
                    }

                    if ($record !== []) {
                        $cases[] = $record;
                    }
                }
            }

            $entities['testCases'] = $cases;
        } catch (\Throwable $exception) {
            $errors['testCases'] = mb_substr($exception->getMessage(), 0, 160);
        }

        arsort($qualityDimensions);
        $totalCases = $counts['testCases'];
        $dataQuality = [
            'total' => $totalCases,
            'success' => $qualityStatuses['success'],
            'failed' => $qualityStatuses['failed'],
            'aborted' => $qualityStatuses['aborted'],
            'queued' => $qualityStatuses['queued'],
            'other' => $qualityStatuses['other'],
            'passRate' => $totalCases > 0
                ? round($qualityStatuses['success'] / max(1, $totalCases - $qualityStatuses['queued']) * 100, 1)
                : null,
            'dimensions' => $qualityDimensions,
        ];

        $complete = $errors === [];

        return new NormalisedEvidence(
            externalId: 'openmetadata:inventory',
            evidenceType: self::INVENTORY_EVIDENCE_TYPE,
            status: $complete ? ControlStatus::Effective : ControlStatus::Unknown,
            collectedAt: $capturedAt,
            payload: [
                'source' => 'openmetadata',
                'counts' => $counts,
                'services' => $entities['services'] ?? [],
                'databases' => $entities['databases'] ?? [],
                'schemas' => $entities['schemas'] ?? [],
                'pipelines' => $entities['pipelines'] ?? [],
                'dashboards' => $entities['dashboards'] ?? [],
                'topics' => $entities['topics'] ?? [],
                'mlModels' => $entities['mlModels'] ?? [],
                'domains' => $entities['domains'] ?? [],
                'glossaries' => $entities['glossaries'] ?? [],
                'testCases' => $entities['testCases'] ?? [],
                'dataQuality' => $dataQuality,
                'errors' => $errors,
                'paginationComplete' => $complete,
                'capturedAt' => $capturedAt->toIso8601ZuluString(),
            ],
            controlIdentifier: $this->controlIdentifier($source),
        );
    }

    protected function connect(EvidenceSource $source): void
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

        $names = config('openmetadata.classification_names', ['PII']);
        $this->classificationNames = is_array($names)
            ? array_values(array_filter(array_map(
                fn (mixed $name): string => strtolower(trim((string) $name)),
                $names
            )))
            : ['pii'];

        $map = config('openmetadata.tag_map', []);
        $this->tagMap = [];

        if (is_array($map)) {
            foreach ($map as $tag => $code) {
                if (is_string($tag) && is_string($code) && $tag !== '' && $code !== '') {
                    $this->tagMap[$tag] = $code;
                }
            }
        }

        $this->client = Http::grcReadOnly($this->apiRoot($baseUrl), trim($token), [], $this->caBundle($configuration))
            ->acceptJson()
            ->timeout(max(1, min(120, (int) ($configuration['timeout'] ?? 15))))
            ->connectTimeout(5);
    }

    /**
     * Follow the cursor to the end. A truncated catalog is a failed collection,
     * never a smaller estate.
     *
     * @param  array<string, string|int>  $query
     * @return \Generator<int, array<string, mixed>>
     */
    protected function paginate(string $path, array $query = []): \Generator
    {
        $after = null;
        $pages = 0;
        $seen = 0;
        $total = null;

        while (true) {
            if ($pages >= $this->maxPages) {
                throw new RuntimeException(
                    'OpenMetadata returned more rows than the connector may page through. '
                    .'Raise OPENMETADATA_MAX_PAGES before enabling this source.'
                );
            }

            $requestQuery = $query + ['limit' => $this->pageSize];

            if ($after !== null) {
                $requestQuery['after'] = $after;
            }

            $payload = $this->get($path, $requestQuery);
            $items = $payload['data'] ?? null;

            if (! is_array($items)) {
                throw new InvalidArgumentException("OpenMetadata returned no data list for {$path}.");
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    $seen++;
                    yield $item;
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
                'OpenMetadata reports %d rows for %s but the connector read %d.',
                $total,
                $path,
                $seen,
            ));
        }
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    protected function get(string $path, array $query = []): array
    {
        $response = $this->client()->get($path, $query);
        $response->throw();

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new InvalidArgumentException("OpenMetadata returned a non-object payload for {$path}.");
        }

        return $payload;
    }

    protected function client(): PendingRequest
    {
        if ($this->client === null) {
            throw new RuntimeException('The OpenMetadata client is not configured.');
        }

        return $this->client;
    }

    /**
     * @param  array<string, mixed>  $table
     */
    protected function serviceKey(array $table): string
    {
        $qualifiedName = $this->string($table['fullyQualifiedName'] ?? null);

        if ($qualifiedName !== null) {
            $parts = explode('.', $qualifiedName);

            if ($parts[0] !== '') {
                return $parts[0];
            }
        }

        $service = is_array($table['service'] ?? null) ? $table['service'] : [];
        $name = $this->string($service['name'] ?? null)
            ?? $this->string($service['fullyQualifiedName'] ?? null);

        return $name === null ? 'unknown' : explode('.', $name)[0];
    }

    /**
     * The database reference comes from the table entity, falling back to the
     * service.database.schema.table fully qualified name.
     *
     * @param  array<string, mixed>  $table
     */
    protected function databaseName(array $table): ?string
    {
        $database = is_array($table['database'] ?? null) ? $table['database'] : [];
        $name = $this->string($database['name'] ?? null);

        if ($name !== null) {
            return $name;
        }

        $parts = $this->fqnParts($table);

        return count($parts) >= 4 && $parts[1] !== '' ? $parts[1] : null;
    }

    /**
     * @param  array<string, mixed>  $table
     */
    protected function schemaName(array $table): ?string
    {
        $schema = is_array($table['databaseSchema'] ?? null) ? $table['databaseSchema'] : [];
        $name = $this->string($schema['name'] ?? null);

        if ($name !== null) {
            return $name;
        }

        $parts = $this->fqnParts($table);

        if (count($parts) >= 4) {
            return $parts[2] !== '' ? $parts[2] : null;
        }

        return count($parts) === 3 && $parts[1] !== '' ? $parts[1] : null;
    }

    /**
     * @param  array<string, mixed>  $table
     * @return array<int, string>
     */
    protected function fqnParts(array $table): array
    {
        $fqn = $this->string($table['fullyQualifiedName'] ?? null);

        if ($fqn === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode('.', $fqn)),
            static fn (string $part): bool => $part !== '',
        ));
    }

    /**
     * @param  array<string, mixed>  $table
     */
    protected function serviceType(array $table): ?string
    {
        $service = is_array($table['service'] ?? null) ? $table['service'] : [];

        return $this->string($service['type'] ?? null)
            ?? $this->string($service['serviceType'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $table
     */
    protected function hasOwner(array $table): bool
    {
        $owners = $table['owners'] ?? null;

        return is_array($owners) && $owners !== [];
    }

    /**
     * @param  array<string, mixed>  $table
     * @return array<int, string>
     */
    protected function ownerNames(array $table): array
    {
        $owners = $table['owners'] ?? null;

        if (! is_array($owners)) {
            return [];
        }

        $names = [];

        foreach ($owners as $owner) {
            $name = null;

            if (is_array($owner)) {
                $name = $this->string($owner['displayName'] ?? null)
                    ?? $this->string($owner['name'] ?? null)
                    ?? $this->string($owner['email'] ?? null);
            } elseif (is_string($owner)) {
                $name = trim($owner);
            }

            if ($name !== null && $name !== '') {
                $names[$name] = true;
            }
        }

        return array_slice(array_keys($names), 0, 5);
    }

    /**
     * All safe owner identifiers used only for exact matching to an OpenGRC
     * user. These are kept separate from the display names.
     *
     * @param  array<string, mixed>  $table
     * @return array<int, string>
     */
    protected function ownerKeys(array $table): array
    {
        $owners = $table['owners'] ?? null;

        if (! is_array($owners)) {
            return [];
        }

        $keys = [];

        foreach ($owners as $owner) {
            if (! is_array($owner)) {
                continue;
            }

            foreach (['displayName', 'name', 'email'] as $field) {
                $value = $this->string($owner[$field] ?? null);

                if ($value !== null) {
                    $keys[$value] = true;
                }
            }
        }

        return array_slice(array_keys($keys), 0, 20);
    }

    /**
     * @param  array<string, mixed>  $table
     */
    protected function columnCount(array $table): int
    {
        $columns = $table['columns'] ?? null;

        return is_array($columns) ? count($columns) : 0;
    }

    /**
     * Classification tag FQNs on the table and its columns.
     *
     * @param  array<string, mixed>  $table
     * @return array<int, string>
     */
    protected function classificationTags(array $table): array
    {
        $tags = [];

        foreach ($this->tagFqns($table['tags'] ?? null) as $tag) {
            if ($this->isClassificationTag($tag)) {
                $tags[$tag] = true;
            }
        }

        $columns = $table['columns'] ?? null;

        if (is_array($columns)) {
            foreach ($columns as $column) {
                if (! is_array($column)) {
                    continue;
                }

                foreach ($this->tagFqns($column['tags'] ?? null) as $tag) {
                    if ($this->isClassificationTag($tag)) {
                        $tags[$tag] = true;
                    }
                }
            }
        }

        return array_keys($tags);
    }

    /**
     * @return array<int, string>
     */
    protected function tagFqns(mixed $tags): array
    {
        if (! is_array($tags)) {
            return [];
        }

        $values = [];

        foreach ($tags as $tag) {
            $fqn = null;

            if (is_string($tag)) {
                $fqn = $tag;
            } elseif (is_array($tag)) {
                $fqn = $this->string($tag['tagFQN'] ?? null)
                    ?? $this->string($tag['fullyQualifiedName'] ?? null);
            }

            if ($fqn !== null) {
                $values[$fqn] = true;
            }
        }

        return array_keys($values);
    }

    protected function isClassificationTag(string $tag): bool
    {
        $root = strtolower(explode('.', $tag, 2)[0]);

        return in_array($root, $this->classificationNames, true);
    }

    /**
     * @param  array<string, int>  $tags
     * @return array<string, int>
     */
    protected function topTags(array $tags): array
    {
        arsort($tags);

        return array_slice($tags, 0, 20, true);
    }

    protected function percent(int $value, int $total): float
    {
        return $total > 0 ? round($value / $total * 100, 1) : 0.0;
    }

    /**
     * @param  array<string, mixed>  $configuration
     */
    protected function caBundle(array $configuration): ?string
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

    /**
     * Accept both https://catalog.example/api and https://catalog.example/api/v1.
     */
    protected function apiRoot(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');

        return preg_replace('#/v1$#', '', $baseUrl) ?? $baseUrl;
    }

    protected function controlIdentifier(EvidenceSource $source): ?string
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $identifier = $configuration['control_identifier'] ?? null;

        return is_string($identifier) && trim($identifier) !== '' ? trim($identifier) : null;
    }

    protected function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
