<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceHealth;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\Estate;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Asset;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\ServiceStatusSnapshot;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EstatePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
        $this->withoutVite();
    }

    #[Test]
    public function the_estate_control_plane_joins_cmdb_catalog_and_integrations_without_secrets(): void
    {
        config([
            'services.authentik.base_url' => 'https://auth.example.test',
            'services.authentik.client_id' => 'opengrc',
            'services.openbao.base_url' => 'https://secrets.example.test:8200',
            'services.openbao.token' => 'metadata-token',
        ]);

        $editor = User::factory()->create(['role' => UserRole::Editor]);

        Asset::create([
            'asset_tag' => 'web-01',
            'name' => 'Web 01',
            'hostname' => 'web-01',
            'ip_address' => '172.16.16.90',
            'is_active' => true,
            'assigned_to_user_id' => $editor->getKey(),
        ]);

        $source = EvidenceSource::create([
            'name' => 'Wazuh (production)',
            'type' => EvidenceSourceType::Wazuh,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://wazuh.test:55000',
                'password' => 'do-not-render-this-secret',
            ],
            'health_status' => EvidenceSourceHealth::Healthy,
            'last_successful_at' => now(),
        ]);

        EvidenceSource::create([
            'name' => 'OpenMetadata (production)',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://catalog.example.test/api',
                'token' => 'catalog-reader-token',
            ],
            'health_status' => EvidenceSourceHealth::Healthy,
            'last_successful_at' => now(),
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Completed,
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'job_id' => $job->getKey(),
            'external_id' => 'openmetadata:catalog:labdb',
            'evidence_type' => 'catalog-governance',
            'status' => ControlStatus::Failed,
            'collected_at' => now(),
            'payload' => [
                'source' => 'openmetadata',
                'service' => ['name' => 'Lab PostgreSQL', 'type' => 'postgres'],
                'tableCount' => 4,
                'columnCount' => 20,
                'ownedTableCount' => 2,
                'classifiedTableCount' => 1,
            ],
            'payload_sha256' => hash('sha256', 'catalog-payload'),
            'idempotency_key' => hash('sha256', 'catalog-idempotency'),
            'ingested_at' => now(),
        ]);

        $this->actingAs($editor)
            ->get(Estate::getUrl())
            ->assertOk()
            ->assertSee(__('pages.estate.title'))
            ->assertSee('Wazuh (production)')
            ->assertSee('Lab PostgreSQL')
            ->assertSee('50%')
            ->assertSee('25%')
            ->assertSee('OpenBao')
            ->assertSee('Forgejo')
            ->assertSee('https://auth.example.test')
            ->assertSee('https://secrets.example.test:8200/ui/')
            ->assertSee('https://catalog.example.test')
            ->assertDontSee('do-not-render-this-secret')
            ->assertDontSee('catalog-reader-token')
            ->assertDontSee('metadata-token');
    }

    #[Test]
    public function push_producers_show_their_latest_received_evidence_instead_of_being_disabled(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $push = EvidenceSource::create([
            'name' => 'Ransomware posture: wazuh',
            'type' => EvidenceSourceType::Other,
            'enabled' => false,
        ]);

        EvidenceRecord::create([
            'source_id' => $push->getKey(),
            'external_id' => 'ransomware-posture:wazuh',
            'evidence_type' => 'ransomware-posture',
            'status' => ControlStatus::Unknown,
            'collected_at' => now()->subMinutes(5),
            'payload' => ['schema' => 'opengrc.ransomware-posture/v1'],
            'payload_sha256' => hash('sha256', 'push-payload'),
            'idempotency_key' => hash('sha256', 'push-idempotency'),
            'ingested_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($editor)
            ->get(Estate::getUrl())
            ->assertOk()
            ->assertSee('Ransomware posture: wazuh')
            ->assertSee(__('pages.estate.sources_type_push'))
            ->assertSee(__('pages.estate.sources_receiving'))
            ->assertSee(__('pages.estate.sources_records', ['count' => '1']))
            ->assertDontSee('('.__('pages.estate.platform_status.disabled').')');
    }

    #[Test]
    public function the_estate_catalog_card_uses_the_latest_catalog_inventory_counts(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $source = EvidenceSource::create([
            'name' => 'OpenMetadata',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => ['base_url' => 'https://catalog.example.test/api', 'token' => 'secret-token'],
            'health_status' => EvidenceSourceHealth::Healthy,
            'last_successful_at' => now(),
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => 'openmetadata:inventory',
            'evidence_type' => 'catalog-inventory',
            'status' => ControlStatus::Effective,
            'collected_at' => now(),
            'payload' => [
                'source' => 'openmetadata',
                'counts' => [
                    'databaseServices' => 1,
                    'databases' => 4,
                    'schemas' => 7,
                    'tables' => 12,
                    'columns' => 40,
                ],
                'services' => [['name' => 'Lab PostgreSQL']],
            ],
            'payload_sha256' => hash('sha256', 'catalog-inventory'),
            'idempotency_key' => hash('sha256', 'catalog-inventory-key'),
            'ingested_at' => now(),
        ]);

        $this->actingAs($editor)
            ->get(Estate::getUrl())
            ->assertOk()
            ->assertSee(__('pages.estate.catalog'))
            ->assertSee(__('pages.estate.catalog_inventory_tree', ['databases' => '4', 'schemas' => '7']))
            ->assertSee(__('pages.estate.catalog_columns_count', ['columns' => '40']))
            ->assertSee(__('pages.estate.platforms.catalog_ready', [
                'services' => 1,
                'databases' => 4,
                'schemas' => 7,
                'tables' => '12',
                'columns' => '40',
            ]))
            ->assertDontSee(__('pages.estate.catalog_not_connected'))
            ->assertDontSee('secret-token');
    }

    #[Test]
    public function platform_cards_follow_the_latest_service_probe_snapshot(): void
    {
        config([
            'services.openbao.base_url' => 'https://secrets.example.test:8200',
            'services.openbao.token' => 'metadata-token',
        ]);

        ServiceStatusSnapshot::create([
            'service_key' => 'openbao',
            'status' => 'down',
            'http_status' => 503,
            'latency_ms' => 120,
            'error_message' => 'Service unavailable',
            'checked_at' => now(),
        ]);

        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->get(Estate::getUrl())
            ->assertOk()
            ->assertSee(__('command_centre.statuses.down'));
    }

    #[Test]
    public function homepage_card_uses_scoped_api_metadata_without_rendering_the_token(): void
    {
        Cache::flush();
        Http::fake([
            'https://homepage-api.example.test/api/v1/homepage/status' => Http::response([
                'service' => 'homepage',
                'version' => 'v2.11.0',
                'status' => 'ok',
                'categories' => 9,
                'services' => 54,
                'links' => 47,
            ], 200),
        ]);

        config([
            'services.homepage.base_url' => 'https://homepage-api.example.test',
            'services.homepage.token' => 'homepage-api-secret',
            'services.homepage.portal_url' => 'https://homepage.example.test',
        ]);

        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->get(Estate::getUrl())
            ->assertOk()
            ->assertSee('Homepage')
            ->assertSee('9 categories')
            ->assertSee('54 services')
            ->assertSee('47 links')
            ->assertSee('https://homepage.example.test')
            ->assertDontSee('homepage-api-secret');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://homepage-api.example.test/api/v1/homepage/status'
            && $request->hasHeader('Authorization', 'Bearer homepage-api-secret'));
    }

    #[Test]
    public function the_dashboard_links_to_the_estate_control_plane(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->followingRedirects()
            ->get('/app')
            ->assertOk()
            ->assertSee(Estate::getUrl());
    }
}
