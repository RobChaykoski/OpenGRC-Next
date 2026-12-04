<?php

namespace Tests\Feature\Assets;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\MissedAssets;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Asset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MissedAssetsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
        config([
            'agent_deployment.wazuh.manager' => '172.16.16.5',
            'agent_deployment.wazuh.agent_group' => 'test',
        ]);
    }

    #[Test]
    public function an_admin_sees_the_report_and_deployment_commands(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        Asset::factory()->create(['name' => 'web-01', 'hostname' => 'web-01', 'asset_tag' => 'AT-WEB-01']);

        $this->actingAs($admin)
            ->get(MissedAssets::getUrl())
            ->assertOk()
            ->assertSee(__('coverage.title'))
            ->assertSee('web-01')
            ->assertSee('WAZUH_MANAGER="172.16.16.5"')
            ->assertSee('wazuh-agent');
    }

    #[Test]
    public function a_viewer_can_read_the_report_but_not_the_commands(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        Asset::factory()->create(['name' => 'web-01', 'hostname' => 'web-01', 'asset_tag' => 'AT-WEB-01']);

        $this->actingAs($viewer)
            ->get(MissedAssets::getUrl())
            ->assertOk()
            ->assertSee(__('coverage.title'))
            ->assertDontSee('WAZUH_MANAGER="172.16.16.5"')
            ->assertSee(__('coverage.deploy.only_writers'));
    }

    #[Test]
    public function the_gap_filter_and_search_are_available(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        Asset::factory()->create(['name' => 'web-01', 'hostname' => 'web-01', 'asset_tag' => 'AT-WEB-01']);

        $this->actingAs($viewer)
            ->get(MissedAssets::getUrl())
            ->assertOk()
            ->assertSee(__('coverage.filters.gap'))
            ->assertSee(__('coverage.filters.search'));
    }

    #[Test]
    public function a_network_device_shows_network_posture_instead_of_agent_gaps(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $owner = User::factory()->create(['role' => UserRole::Admin]);
        $type = Taxonomy::query()->firstOrCreate(
            ['slug' => 'network-equipment', 'type' => 'asset'],
            ['name' => 'Network Equipment'],
        );

        foreach (['edge-fw-01', 'edge-fw-02'] as $index => $name) {
            Asset::factory()->create([
                'name' => $name,
                'hostname' => $name,
                'asset_tag' => 'AT-FW-0'.($index + 1),
                'assigned_to_user_id' => $owner->getKey(),
                'asset_type_id' => $type->getKey(),
            ]);
        }

        $source = EvidenceSource::create([
            'name' => 'Network posture',
            'type' => EvidenceSourceType::NetworkPosture,
            'enabled' => false,
            'configuration' => [],
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => 'network:edge-fw-01',
            'evidence_type' => 'network-posture',
            'status' => ControlStatus::Unknown,
            'collected_at' => now(),
            'payload' => [
                'identity' => ['hostname' => 'edge-fw-01'],
                'collection' => ['configXml' => ['status' => 'ok']],
                'facts' => ['firmware' => ['version' => '24.7.11']],
            ],
            'payload_sha256' => hash('sha256', 'edge-fw-01'),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(MissedAssets::getUrl())
            ->assertOk()
            ->assertSee('edge-fw-01')
            ->assertSee('edge-fw-02')
            ->assertSee(__('coverage.sources.network_posture'))
            ->assertSee(__('coverage.summary.network_posture'))
            ->assertSee(__('coverage.gaps.missing_network_posture'))
            ->assertDontSee('coverage.gaps.missing_network_posture');
    }
}
