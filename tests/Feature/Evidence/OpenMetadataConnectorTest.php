<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Services\Evidence\ConnectorRegistry;
use App\Services\Evidence\Connectors\OpenMetadataConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class OpenMetadataConnectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'openmetadata.classification_names' => ['PII'],
            'openmetadata.tag_map' => ['PII.Sensitive' => 'personal_information'],
            'openmetadata.page_size' => 2,
            'openmetadata.max_pages' => 10,
            'openmetadata.collect_inventory' => false,
        ]);
    }

    #[Test]
    public function it_aggregates_catalog_governance_per_service(): void
    {
        Http::fakeSequence('https://openmetadata.test/api/v1/tables*')
            ->push([
                'data' => [
                    $this->table('analytics.customers', [['name' => 'Data Team']], ['PII.Sensitive', 'Tier.Tier1']),
                    $this->table('analytics.orders', [], ['Tier.Tier1']),
                ],
                'paging' => ['total' => 3, 'after' => 'cursor-2'],
            ])
            ->push([
                'data' => [
                    $this->table('analytics.events', [['name' => 'Data Team']], []),
                ],
                'paging' => ['total' => 3],
            ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));

        $this->assertCount(1, $records);

        $evidence = $records[0];

        $this->assertSame('openmetadata:catalog:analytics', $evidence->externalId);
        $this->assertSame(OpenMetadataConnector::EVIDENCE_TYPE, $evidence->evidenceType);
        $this->assertSame(ControlStatus::Failed, $evidence->status);
        $this->assertSame(3, $evidence->payload['tableCount']);
        $this->assertSame(6, $evidence->payload['columnCount']);
        $this->assertSame(2, $evidence->payload['ownedTableCount']);
        $this->assertSame(1, $evidence->payload['classifiedTableCount']);
        $this->assertSame(1, $evidence->payload['unownedTableCount']);
        $this->assertSame(2, $evidence->payload['unclassifiedTableCount']);
        $this->assertSame(66.7, $evidence->payload['ownerCoveragePercent']);
        $this->assertSame(33.3, $evidence->payload['classificationCoveragePercent']);
        $this->assertSame(['PII.Sensitive' => 1], $evidence->payload['classificationTags']);
        $this->assertSame(['personal_information' => 1], $evidence->payload['mappedClassifications']);
        $this->assertSame('analytics', $evidence->payload['service']['name']);
        $this->assertTrue($evidence->payload['paginationComplete']);
    }

    #[Test]
    public function it_aggregates_database_metadata_for_compliance_review(): void
    {
        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [
                    $this->tableWithDatabase(
                        'Analytics PostgreSQL.shop.public.customers',
                        'Analytics PostgreSQL',
                        'shop',
                        'public',
                        [['name' => 'Data Team']],
                        ['PII.Sensitive'],
                    ),
                    $this->tableWithDatabase(
                        'Analytics PostgreSQL.shop.public.orders',
                        'Analytics PostgreSQL',
                        'shop',
                        'public',
                        [],
                        [],
                    ),
                ],
                'paging' => ['total' => 2],
            ]),
        ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));
        $database = collect($records)->firstWhere('evidenceType', OpenMetadataConnector::DATABASE_EVIDENCE_TYPE);

        $this->assertNotNull($database);
        $this->assertSame('openmetadata:database:Analytics PostgreSQL.shop', $database->externalId);
        $this->assertSame(ControlStatus::Failed, $database->status);
        $this->assertSame('Analytics PostgreSQL', $database->payload['service']['name']);
        $this->assertSame('shop', $database->payload['database']['name']);
        $this->assertSame(1, $database->payload['schemaCount']);
        $this->assertSame(2, $database->payload['tableCount']);
        $this->assertSame(4, $database->payload['columnCount']);
        $this->assertSame(1, $database->payload['ownedTableCount']);
        $this->assertSame(1, $database->payload['classifiedTableCount']);
        $this->assertSame(1, $database->payload['sensitiveTableCount']);
        $this->assertSame(['PII.Sensitive' => 1], $database->payload['classificationTags']);
        $this->assertSame(['personal_information' => 1], $database->payload['mappedClassifications']);
        $this->assertSame(['Data Team'], $database->payload['owners']);
        $this->assertArrayNotHasKey('rows', $database->payload);
        $this->assertArrayNotHasKey('columns', $database->payload);
    }

    #[Test]
    public function pii_none_is_classified_as_non_sensitive_without_counting_as_sensitive(): void
    {
        config(['openmetadata.tag_map' => [
            'PII.Sensitive' => 'personal_information',
            'PII.NonSensitive' => 'personal_information',
            'PII.None' => 'non_sensitive',
        ]]);

        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [
                    $this->table('analytics.public_catalog', [['name' => 'Data Team']], ['PII.None']),
                ],
                'paging' => ['total' => 1],
            ]),
        ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));
        $governance = collect($records)->firstWhere('evidenceType', OpenMetadataConnector::EVIDENCE_TYPE);

        $this->assertNotNull($governance);
        $this->assertSame(1, $governance->payload['classifiedTableCount']);
        $this->assertSame(0, $governance->payload['sensitiveTableCount']);
        $this->assertSame(['non_sensitive' => 1], $governance->payload['mappedClassifications']);
        $this->assertSame(['PII.None' => 1], $governance->payload['classificationTags']);
    }

    #[Test]
    public function it_consolidates_catalog_inventory_from_openmetadata_services(): void
    {
        config(['openmetadata.collect_inventory' => true]);

        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [$this->table('analytics.customers', [['name' => 'Data Team']], ['PII.Sensitive'])],
                'paging' => ['total' => 1],
            ]),
            'https://openmetadata.test/api/v1/services/databaseServices*' => Http::response([
                'data' => [
                    ['name' => 'Analytics PostgreSQL', 'serviceType' => 'Postgres', 'fullyQualifiedName' => 'Analytics PostgreSQL'],
                ],
                'paging' => ['total' => 1],
            ]),
            'https://openmetadata.test/api/v1/databases*' => Http::response([
                'data' => [
                    ['name' => 'analytics', 'fullyQualifiedName' => 'Analytics PostgreSQL.analytics', 'service' => ['name' => 'Analytics PostgreSQL']],
                ],
                'paging' => ['total' => 1],
            ]),
            'https://openmetadata.test/api/v1/databaseSchemas*' => Http::response([
                'data' => [
                    ['name' => 'public', 'fullyQualifiedName' => 'Analytics PostgreSQL.analytics.public', 'service' => ['name' => 'Analytics PostgreSQL'], 'database' => ['name' => 'analytics']],
                ],
                'paging' => ['total' => 1],
            ]),
            'https://openmetadata.test/api/v1/pipelines*' => Http::response(['data' => [], 'paging' => ['total' => 0]]),
            'https://openmetadata.test/api/v1/dashboards*' => Http::response(['data' => [], 'paging' => ['total' => 0]]),
            'https://openmetadata.test/api/v1/topics*' => Http::response(['data' => [], 'paging' => ['total' => 0]]),
            'https://openmetadata.test/api/v1/mlmodels*' => Http::response(['data' => [], 'paging' => ['total' => 0]]),
            'https://openmetadata.test/api/v1/domains*' => Http::response(['data' => [], 'paging' => ['total' => 0]]),
            'https://openmetadata.test/api/v1/glossaries*' => Http::response(['data' => [], 'paging' => ['total' => 0]]),
            'https://openmetadata.test/api/v1/dataQuality/testCases*' => Http::response([
                'data' => [
                    ['name' => 'schema_ok', 'testCaseStatus' => 'Success', 'entityFQN' => 'Analytics PostgreSQL.analytics.public.customers', 'dataQualityDimension' => ['name' => 'Validity']],
                    ['name' => 'row_fresh', 'testCaseStatus' => 'Failed', 'entityFQN' => 'Analytics PostgreSQL.analytics.public.orders', 'dataQualityDimension' => ['name' => 'Freshness']],
                ],
                'paging' => ['total' => 2],
            ]),
        ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));

        $this->assertCount(2, $records);
        $inventory = collect($records)->firstWhere('evidenceType', OpenMetadataConnector::INVENTORY_EVIDENCE_TYPE);

        $this->assertNotNull($inventory);
        $this->assertSame('openmetadata:inventory', $inventory->externalId);
        $this->assertSame(ControlStatus::Effective, $inventory->status);
        $this->assertSame(1, $inventory->payload['counts']['databaseServices']);
        $this->assertSame(1, $inventory->payload['counts']['databases']);
        $this->assertSame(1, $inventory->payload['counts']['schemas']);
        $this->assertSame(1, $inventory->payload['counts']['tables']);
        $this->assertSame(2, $inventory->payload['counts']['columns']);
        $this->assertSame('Analytics PostgreSQL', $inventory->payload['services'][0]['name']);
        $this->assertSame('analytics', $inventory->payload['databases'][0]['name']);
        $this->assertSame(2, $inventory->payload['counts']['testCases']);
        $this->assertSame(1, $inventory->payload['dataQuality']['success']);
        $this->assertSame(1, $inventory->payload['dataQuality']['failed']);
        $this->assertSame(50.0, $inventory->payload['dataQuality']['passRate']);
        $this->assertSame(['Validity' => 1, 'Freshness' => 1], $inventory->payload['dataQuality']['dimensions']);
        $this->assertTrue($inventory->payload['paginationComplete']);
        $this->assertArrayNotHasKey('schemas', $inventory->payload);
        $this->assertArrayNotHasKey('pipelines', $inventory->payload);
        $this->assertArrayNotHasKey('dashboards', $inventory->payload);
        $this->assertArrayNotHasKey('topics', $inventory->payload);
        $this->assertArrayNotHasKey('mlModels', $inventory->payload);
        $this->assertArrayNotHasKey('domains', $inventory->payload);
        $this->assertArrayNotHasKey('glossaries', $inventory->payload);
        $this->assertArrayNotHasKey('testCases', $inventory->payload);
    }

    #[Test]
    public function system_schemas_are_excluded_from_governance_coverage(): void
    {
        config([
            'openmetadata.exclude_schemas' => ['information_schema', 'pg_catalog'],
            'openmetadata.classification_names' => ['PII', 'SWOCTS'],
            'openmetadata.tag_map' => [
                'PII.Sensitive' => 'personal_information',
                'SWOCTS.Credentials' => 'secret_material',
            ],
        ]);

        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [
                    $this->table('Analytics PostgreSQL.shop.public.customers', [['name' => 'Data Team']], ['PII.Sensitive']),
                    $this->tableWithDatabase(
                        'Analytics PostgreSQL.shop.information_schema.tables',
                        'Analytics PostgreSQL',
                        'shop',
                        'information_schema',
                        [],
                        [],
                    ),
                    $this->table(
                        'Analytics PostgreSQL.shop.public.api_keys',
                        [['name' => 'Data Team']],
                        ['SWOCTS.Credentials'],
                    ),
                ],
                'paging' => ['total' => 3],
            ]),
        ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));
        $governance = collect($records)->firstWhere('evidenceType', OpenMetadataConnector::EVIDENCE_TYPE);

        $this->assertNotNull($governance);
        $this->assertSame(2, $governance->payload['tableCount']);
        $this->assertSame(2, $governance->payload['classifiedTableCount']);
        $this->assertSame(['PII.Sensitive' => 1, 'SWOCTS.Credentials' => 1], $governance->payload['classificationTags']);
        $this->assertSame(['personal_information' => 1, 'secret_material' => 1], $governance->payload['mappedClassifications']);
    }

    #[Test]
    public function metadata_only_services_are_excluded_from_governance_coverage(): void
    {
        config([
            'openmetadata.exclude_services' => ['OpenCyberRange'],
            'openmetadata.collect_inventory' => false,
        ]);

        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [
                    $this->table('Analytics PostgreSQL.shop.public.customers', [['name' => 'Data Team']], ['PII.Sensitive']),
                    $this->table('OpenCyberRange.curriculum.ai.ai-1-1-prompt-injection-basics', [['name' => 'Rob']], ['Classification.Restricted']),
                ],
                'paging' => ['total' => 2],
            ]),
        ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));
        $governance = collect($records)->firstWhere('evidenceType', OpenMetadataConnector::EVIDENCE_TYPE);

        $this->assertNotNull($governance);
        $this->assertSame('Analytics PostgreSQL', $governance->payload['service']['name']);
        $this->assertSame(1, $governance->payload['tableCount']);
        $this->assertCount(2, $records);
        $this->assertFalse(collect($records)->contains(
            fn ($record): bool => str_contains($record->externalId, 'OpenCyberRange')
        ));
    }

    #[Test]
    public function a_fully_governed_catalog_is_effective(): void
    {
        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [
                    $this->table('warehouse.customers', [['name' => 'Data Team']], ['PII.Sensitive']),
                    $this->table('warehouse.orders', [['name' => 'Data Team']], ['PII.NonSensitive']),
                ],
                'paging' => ['total' => 2],
            ]),
        ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));

        $this->assertCount(1, $records);
        $this->assertSame(ControlStatus::Effective, $records[0]->status);
        $this->assertSame(100.0, $records[0]->payload['ownerCoveragePercent']);
        $this->assertSame(100.0, $records[0]->payload['classificationCoveragePercent']);
    }

    #[Test]
    public function every_request_is_a_read_with_the_bot_token(): void
    {
        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [],
                'paging' => ['total' => 0],
            ]),
        ]);

        iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->hasHeader('Authorization', 'Bearer bot-token')
            && $request->hasHeader('Accept', 'application/json'));

        Http::assertNotSent(fn (Request $request): bool => ! in_array($request->method(), ['GET', 'HEAD'], true));
    }

    #[Test]
    public function the_api_root_accepts_an_optional_v1_suffix(): void
    {
        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [],
                'paging' => ['total' => 0],
            ]),
        ]);

        iterator_to_array(app(OpenMetadataConnector::class)->collect(
            $this->source(['configuration' => [
                'base_url' => 'https://openmetadata.test/api/v1',
                'token' => 'bot-token',
            ]])
        ));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://openmetadata.test/api/v1/tables?fields=columns%2Ctags%2Cowners%2Cservice&limit=2');
    }

    #[Test]
    public function an_empty_catalog_is_unknown_not_clean(): void
    {
        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [],
                'paging' => ['total' => 0],
            ]),
        ]);

        $records = iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));

        $this->assertCount(1, $records);
        $this->assertSame('openmetadata:catalog', $records[0]->externalId);
        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertSame('no_tables', $records[0]->payload['reason']);
    }

    #[Test]
    public function a_truncated_catalog_fails_loudly(): void
    {
        config(['openmetadata.max_pages' => 1]);

        Http::fakeSequence('https://openmetadata.test/api/v1/tables*')
            ->push([
                'data' => [$this->table('analytics.customers')],
                'paging' => ['total' => 2, 'after' => 'cursor-2'],
            ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPENMETADATA_MAX_PAGES');

        iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));
    }

    #[Test]
    public function a_count_mismatch_fails_loudly(): void
    {
        Http::fake([
            'https://openmetadata.test/api/v1/tables*' => Http::response([
                'data' => [$this->table('analytics.customers')],
                'paging' => ['total' => 2],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reports 2 rows');

        iterator_to_array(app(OpenMetadataConnector::class)->collect($this->source()));
    }

    #[Test]
    public function a_source_without_a_token_is_rejected(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bot token');

        iterator_to_array(app(OpenMetadataConnector::class)->collect(
            $this->source(['configuration' => [
                'base_url' => 'https://openmetadata.test/api',
                'token' => '',
            ]])
        ));
    }

    #[Test]
    public function the_connector_is_registered_for_the_openmetadata_source_type(): void
    {
        $connector = app(ConnectorRegistry::class)->for($this->source());

        $this->assertInstanceOf(OpenMetadataConnector::class, $connector);
    }

    /**
     * @param  array<int, array<string, mixed>>  $owners
     * @param  array<int, string>  $tags
     * @return array<string, mixed>
     */
    private function table(string $fqn, array $owners = [], array $tags = []): array
    {
        return [
            'name' => substr($fqn, (int) strrpos($fqn, '.') + 1),
            'fullyQualifiedName' => $fqn,
            'service' => [
                'name' => explode('.', $fqn)[0],
                'type' => 'databaseService',
            ],
            'owners' => $owners,
            'tags' => [],
            'columns' => [
                ['name' => 'id', 'tags' => []],
                ['name' => 'value', 'tags' => array_map(
                    fn (string $tag): array => ['tagFQN' => $tag],
                    $tags
                )],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $owners
     * @param  array<int, string>  $tags
     * @return array<string, mixed>
     */
    private function tableWithDatabase(
        string $fqn,
        string $service,
        string $database,
        string $schema,
        array $owners = [],
        array $tags = [],
    ): array {
        return [
            'name' => substr($fqn, (int) strrpos($fqn, '.') + 1),
            'fullyQualifiedName' => $fqn,
            'service' => [
                'name' => $service,
                'type' => 'databaseService',
            ],
            'database' => ['name' => $database],
            'databaseSchema' => ['name' => $schema],
            'owners' => $owners,
            'tags' => [],
            'columns' => [
                ['name' => 'id', 'tags' => []],
                ['name' => 'value', 'tags' => array_map(
                    fn (string $tag): array => ['tagFQN' => $tag],
                    $tags
                )],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function source(array $overrides = []): EvidenceSource
    {
        return EvidenceSource::create(array_merge([
            'name' => 'OpenMetadata',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://openmetadata.test/api',
                'token' => 'bot-token',
            ],
        ], $overrides));
    }
}
