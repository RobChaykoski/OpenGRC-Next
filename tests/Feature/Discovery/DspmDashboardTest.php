<?php

namespace Tests\Feature\Discovery;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\DataPosture;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\DiscoveryFinding;
use App\Models\DiscoveryScan;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DspmDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_admin_can_open_the_data_posture_page(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee(__('dspm.title'))
            ->assertSee('DLP')
            ->assertSee('DSPM')
            ->assertSee(__('dspm.metrics.coverage'))
            ->assertSee(__('dspm.metrics.freshness'))
            ->assertSee(__('dspm.catalog.heading'))
            ->assertSee(__('dspm.catalog.not_configured'))
            ->assertSee(__('dspm.sql.heading'))
            ->assertSee(__('dspm.sql.not_configured'));
    }

    #[Test]
    public function a_viewer_can_read_the_page(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($viewer)
            ->get(DataPosture::getUrl())
            ->assertOk();
    }

    #[Test]
    public function the_dashboard_shows_aggregates_without_paths_or_previews(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $scan = DiscoveryScan::create([
            'remote_id' => 'scan-dspm-1',
            'asset_id' => 'asset-dspm-1',
            'asset_name' => 'billing-01',
            'profile_id' => 'profile-dspm-1',
            'profile_name' => 'Finance baseline',
            'status' => 'completed',
            'files_seen' => 10,
            'files_scanned' => 10,
            'findings_count' => 1,
            'synced_at' => now(),
        ]);

        DiscoveryFinding::create([
            'remote_id' => 'finding-dspm-1',
            'discovery_scan_id' => $scan->getKey(),
            'remote_scan_id' => $scan->remote_id,
            'asset_id' => $scan->asset_id,
            'asset_name' => $scan->asset_name,
            'detector_key' => 'ca_sin',
            'category' => 'pii',
            'severity' => 'critical',
            'classification' => 'restricted',
            'path' => '/srv/finance/customers.csv',
            'match_preview' => '04****86',
            'match_sha256' => str_repeat('b', 64),
            'confidence' => 0.9,
            'status' => 'open',
            'remote_created_at' => now()->subDay(),
            'synced_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee('billing-01')
            ->assertDontSee('/srv/finance/customers.csv')
            ->assertDontSee('04****86');
    }

    #[Test]
    public function the_catalog_widget_uses_the_latest_inventory_counts_when_governance_is_not_yet_available(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $source = EvidenceSource::create([
            'name' => 'OpenMetadata',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => [],
        ]);

        $payload = [
            'source' => 'openmetadata',
            'counts' => [
                'databaseServices' => 2,
                'databases' => 9,
                'schemas' => 11,
                'tables' => 627,
                'columns' => 6587,
            ],
            'services' => [
                ['name' => 'Analytics PostgreSQL'],
                ['name' => 'OpenCyberRange Lab'],
            ],
            'dataQuality' => [
                'total' => 5,
                'success' => 4,
                'failed' => 1,
                'passRate' => 80.0,
            ],
        ];

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => 'openmetadata:inventory',
            'evidence_type' => 'catalog-inventory',
            'status' => ControlStatus::Effective,
            'collected_at' => now(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee(__('dspm.catalog.heading'))
            ->assertSee(__('dspm.catalog.inventory_detail', [
                'databases' => '9',
                'schemas' => '11',
                'tables' => '627',
                'columns' => '6,587',
            ]))
            ->assertSee(__('dspm.catalog.coverage_unknown'))
            ->assertSee('80%')
            ->assertSee(__('dspm.catalog.quality_detail', ['tests' => '5', 'failed' => '1']))
            ->assertDontSee('Analytics PostgreSQL');
    }

    #[Test]
    public function the_catalog_widget_shows_aggregate_coverage_without_table_names(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $source = EvidenceSource::create([
            'name' => 'OpenMetadata',
            'type' => EvidenceSourceType::Other,
            'enabled' => true,
            'configuration' => [],
        ]);

        $payload = [
            'source' => 'openmetadata',
            'service' => ['name' => 'analytics', 'type' => 'databaseService'],
            'tableCount' => 4,
            'columnCount' => 12,
            'ownedTableCount' => 3,
            'classifiedTableCount' => 2,
            'unownedTableCount' => 1,
            'unclassifiedTableCount' => 2,
            'ownerCoveragePercent' => 75.0,
            'classificationCoveragePercent' => 50.0,
            'classificationTags' => ['PII.Sensitive' => 2],
            'mappedClassifications' => ['personal_information' => 2],
        ];

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => 'openmetadata:catalog:analytics',
            'evidence_type' => 'catalog-governance',
            'status' => ControlStatus::Unknown,
            'collected_at' => now(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee(__('dspm.catalog.heading'))
            ->assertSee('75%')
            ->assertSee('50%')
            ->assertSee(__('dspm.catalog.owners_detail', ['owned' => '3', 'total' => '4']))
            ->assertDontSee('analytics.customers');
    }
}
