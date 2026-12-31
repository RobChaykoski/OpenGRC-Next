<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\DataExposure;
use App\Enums\EvidenceSourceType;
use App\Models\Application;
use App\Models\Asset;
use App\Models\DataAsset;
use App\Models\DataClassification;
use App\Models\EvidenceSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenMetadataCatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $tables = [];

    /** @var list<array<string, mixed>> */
    private array $services = [];

    private bool $failRequests = false;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'openmetadata.classification_names' => ['PII'],
            'openmetadata.tag_map' => [
                'PII.Sensitive' => 'personal_information',
                'PII.NonSensitive' => 'personal_information',
            ],
            'openmetadata.page_size' => 100,
            'openmetadata.max_pages' => 10,
            'openmetadata.exclude_schemas' => ['information_schema', 'pg_catalog', 'pg_toast', 'mysql', 'performance_schema', 'sys'],
        ]);

        Http::fake(function (Request $request) {
            if ($this->failRequests) {
                return Http::response(['message' => 'nope'], 500);
            }

            if (str_contains($request->url(), '/v1/services/databaseServices')) {
                return Http::response([
                    'data' => $this->services,
                    'paging' => ['total' => count($this->services)],
                ]);
            }

            return Http::response([
                'data' => $this->tables,
                'paging' => ['total' => count($this->tables)],
            ]);
        });
    }

    public function test_it_syncs_catalog_tables_into_data_assets_and_links_database_services(): void
    {
        $owner = User::factory()->create([
            'name' => 'Rob Chaykoski',
            'email' => 'rob@swocts.com',
        ]);
        $asset = Asset::query()->create([
            'asset_tag' => 'OCR',
            'name' => 'OCR database host',
            'hostname' => 'ocr',
            'ip_address' => '172.16.16.41',
        ]);
        $classification = $this->classification();
        $source = $this->source();

        $this->fakeCatalog([
            $this->service(['hostPort' => '172.16.16.41:5432', 'database' => 'analytics']),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', [
                'description' => 'Customer master data',
                'tag' => 'PII.Sensitive',
            ]),
            $this->table('Analytics PostgreSQL.analytics.public.orders', [
                'tag' => 'PII.NonSensitive',
            ]),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();

        $application = Application::query()->where('source', 'openmetadata')->sole();
        $this->assertSame('Analytics PostgreSQL', $application->name);
        $this->assertSame(ApplicationType::SERVER, $application->type);
        $this->assertSame(ApplicationStatus::DISCOVERED, $application->status);
        $this->assertSame($owner->getKey(), $application->owner_id);
        $this->assertTrue($application->assets()->whereKey($asset->getKey())->exists());
        $this->assertStringNotContainsString('password', strtolower((string) $application->notes));
        $this->assertStringNotContainsString('token', strtolower((string) $application->notes));

        $customers = DataAsset::query()->where('name', 'Analytics PostgreSQL.analytics.public.customers')->sole();
        $this->assertStringStartsWith('OM-', $customers->code);
        $this->assertSame('Customer master data', $customers->description);
        $this->assertSame($owner->getKey(), $customers->owner_id);
        $this->assertSame($classification->getKey(), $customers->classification_id);
        $this->assertSame(4, $customers->sensitivity);
        $this->assertSame(['pii'], $customers->data_types);
        $this->assertSame('suggested', $customers->classification_status);
        $this->assertSame('PII.Sensitive', $customers->classification_source);
        $this->assertSame(DataExposure::UNKNOWN, $customers->exposure);
        $this->assertSame($application->getKey(), $customers->application_id);
        $this->assertSame($asset->getKey(), $customers->asset_id);
        $this->assertTrue($customers->is_active);

        $orders = DataAsset::query()->where('name', 'Analytics PostgreSQL.analytics.public.orders')->sole();
        $this->assertSame($classification->getKey(), $orders->classification_id);
        $this->assertSame(3, $orders->sensitivity);
        $this->assertSame(['pii'], $orders->data_types);

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer bot-token'));
    }

    public function test_resync_is_idempotent_and_deactivates_tables_removed_from_the_catalog(): void
    {
        User::factory()->create(['name' => 'Rob Chaykoski', 'email' => 'rob@swocts.com']);
        $this->classification();
        $this->source();

        $this->fakeCatalog([
            $this->service(['hostPort' => '172.16.16.41:5432']),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.Sensitive']),
            $this->table('Analytics PostgreSQL.analytics.public.orders', ['tag' => 'PII.NonSensitive']),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();
        $this->assertSame(2, DataAsset::query()->count());
        $this->assertSame(1, Application::query()->count());

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();
        $this->assertSame(2, DataAsset::query()->count());
        $this->assertSame(1, Application::query()->count());

        $this->fakeCatalog([
            $this->service(['hostPort' => '172.16.16.41:5432']),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.Sensitive']),
            $this->table('Analytics PostgreSQL.analytics.public.invoices', ['tag' => 'PII.NonSensitive']),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();

        $this->assertSame(3, DataAsset::query()->count());
        $this->assertFalse(DataAsset::query()->where('name', 'Analytics PostgreSQL.analytics.public.orders')->sole()->is_active);
        $this->assertTrue(DataAsset::query()->where('name', 'Analytics PostgreSQL.analytics.public.invoices')->sole()->is_active);
    }

    public function test_system_schemas_are_not_mirrored_and_are_deactivated_on_resync(): void
    {
        User::factory()->create(['name' => 'Rob Chaykoski', 'email' => 'rob@swocts.com']);
        $this->classification();
        $this->source();

        $this->fakeCatalog([
            $this->service(),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.Sensitive']),
            $this->table('Analytics PostgreSQL.analytics.information_schema.tables', ['tag' => 'PII.None']),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();

        $this->assertSame(1, DataAsset::query()->count());
        $this->assertNull(DataAsset::query()->where('name', 'like', '%information_schema%')->first());
        $this->assertTrue(DataAsset::query()->where('name', 'Analytics PostgreSQL.analytics.public.customers')->sole()->is_active);

        $this->fakeCatalog([
            $this->service(),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.Sensitive']),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();
        $this->assertSame(1, DataAsset::query()->count());
    }

    public function test_metadata_only_services_are_not_mirrored_into_data_assets(): void
    {
        User::factory()->create(['name' => 'Rob Chaykoski', 'email' => 'rob@swocts.com']);
        $this->classification();
        $this->source();

        config(['openmetadata.exclude_services' => ['OpenCyberRange']]);

        $this->fakeCatalog([
            $this->service(),
            $this->service([
                'name' => 'OpenCyberRange',
                'displayName' => 'OpenCyberRange',
                'fullyQualifiedName' => 'OpenCyberRange',
                'serviceType' => 'CustomDatabase',
                'owners' => [['name' => 'rob', 'displayName' => 'Rob Chaykoski', 'type' => 'user']],
            ]),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.Sensitive']),
            $this->table('OpenCyberRange.curriculum.ai.ai-1-1-prompt-injection-basics', [
                'service' => ['name' => 'OpenCyberRange', 'type' => 'databaseService', 'fullyQualifiedName' => 'OpenCyberRange'],
                'tag' => 'Classification.Restricted',
            ]),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();

        $this->assertSame(1, DataAsset::query()->count());
        $this->assertSame(1, Application::query()->count());
        $this->assertSame('Analytics PostgreSQL', Application::query()->sole()->name);
        $this->assertNull(DataAsset::query()->where('name', 'like', 'OpenCyberRange.%')->first());
    }

    public function test_a_human_confirmed_classification_survives_catalog_resync(): void
    {
        $reviewer = User::factory()->create(['name' => 'Rob Chaykoski', 'email' => 'rob@swocts.com']);
        $classification = $this->classification();
        $other = DataClassification::query()->firstOrCreate(
            ['code' => 'secret_material'],
            ['label' => 'Secret Material', 'level' => 'restricted'],
        );
        $this->source();

        $this->fakeCatalog([
            $this->service(),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.Sensitive']),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();
        $asset = DataAsset::query()->sole();
        $asset->forceFill([
            'classification_id' => $other->getKey(),
            'classification_source' => 'manual',
            'classification_status' => DataAsset::CLASSIFICATION_CONFIRMED,
            'sensitivity' => 4,
            'data_types' => ['credentials'],
        ])->save();

        $this->fakeCatalog([
            $this->service(),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.NonSensitive']),
        ]);

        $this->artisan('opengrc:openmetadata:sync')->assertSuccessful();
        $asset->refresh();

        $this->assertSame($other->getKey(), $asset->classification_id);
        $this->assertSame('manual', $asset->classification_source);
        $this->assertSame(DataAsset::CLASSIFICATION_CONFIRMED, $asset->classification_status);
        $this->assertSame(['credentials'], $asset->data_types);
    }

    public function test_dry_run_writes_nothing(): void
    {
        User::factory()->create(['name' => 'Rob Chaykoski', 'email' => 'rob@swocts.com']);
        $this->classification();
        $this->source();

        $this->fakeCatalog([
            $this->service(['hostPort' => '172.16.16.41:5432']),
        ], [
            $this->table('Analytics PostgreSQL.analytics.public.customers', ['tag' => 'PII.Sensitive']),
        ]);

        $this->artisan('opengrc:openmetadata:sync', ['--dry-run' => true, '--json' => true])
            ->expectsOutputToContain('"dry_run": true')
            ->assertSuccessful();

        $this->assertSame(0, Application::query()->count());
        $this->assertSame(0, DataAsset::query()->count());
    }

    public function test_a_catalog_error_fails_without_writing(): void
    {
        $this->source();

        $this->failRequests = true;

        $this->artisan('opengrc:openmetadata:sync')->assertFailed();
        $this->assertSame(0, DataAsset::query()->count());
        $this->assertSame(0, Application::query()->count());
    }

    /**
     * @param  list<array<string, mixed>>  $services
     * @param  list<array<string, mixed>>  $tables
     */
    private function fakeCatalog(array $services, array $tables): void
    {
        $this->services = $services;
        $this->tables = $tables;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function service(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Analytics PostgreSQL',
            'displayName' => 'Analytics PostgreSQL',
            'fullyQualifiedName' => 'Analytics PostgreSQL',
            'serviceType' => 'Postgres',
            'description' => 'Analytics warehouse',
            'owners' => [['name' => 'rob', 'displayName' => 'Rob Chaykoski', 'type' => 'user']],
            'connection' => [
                'config' => [
                    'hostPort' => '172.16.16.41:5432',
                    'database' => 'analytics',
                    'username' => 'reader',
                    'password' => 'DO-NOT-PERSIST-THIS',
                ],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function table(string $fqn, array $overrides = []): array
    {
        $table = substr($fqn, (int) strrpos($fqn, '.') + 1);
        $tag = $overrides['tag'] ?? 'PII.None';

        return array_merge([
            'name' => $table,
            'fullyQualifiedName' => $fqn,
            'service' => [
                'name' => 'Analytics PostgreSQL',
                'type' => 'databaseService',
                'fullyQualifiedName' => 'Analytics PostgreSQL',
            ],
            'owners' => [['name' => 'rob', 'displayName' => 'Rob Chaykoski', 'type' => 'user']],
            'description' => null,
            'tags' => [['tagFQN' => $tag]],
            'columns' => [
                ['name' => 'id', 'tags' => []],
                ['name' => 'customer_id', 'tags' => []],
            ],
        ], array_diff_key($overrides, ['tag' => true]));
    }

    private function classification(): DataClassification
    {
        return DataClassification::query()->firstOrCreate(
            ['code' => 'personal_information'],
            ['label' => 'Personal Information', 'level' => 'confidential'],
        );
    }

    private function source(): EvidenceSource
    {
        return EvidenceSource::query()->create([
            'name' => 'OpenMetadata (test)',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://openmetadata.test/api',
                'token' => 'bot-token',
            ],
        ]);
    }
}
