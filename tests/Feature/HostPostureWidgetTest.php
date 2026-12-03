<?php

namespace Tests\Feature;

use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\DataPosture;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Asset;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use App\Services\Posture\PostureInventoryIngestor;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HostPostureWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function a_guest_cannot_open_the_page(): void
    {
        $this->get(DataPosture::getUrl())->assertRedirect();
    }

    #[Test]
    public function a_host_that_never_reported_is_not_a_clean_zero(): void
    {
        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($user)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee('Host posture')
            ->assertSee('No posture inventory ingested yet')
            ->assertSee('No host has reported an inventory yet')
            ->assertSee('Never')
            ->assertDontSee('Every collector on every reporting host was readable');
    }

    #[Test]
    public function an_unreadable_collector_is_named_not_hidden_behind_zero(): void
    {
        $this->ingest('web-01', now()->toIso8601String(), [
            'systemd' => ['status' => 'ok', 'items' => 14],
            'docker' => ['status' => 'unavailable', 'reason' => 'no docker socket'],
        ]);

        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($user)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee('1 / 1')
            ->assertSee('Could not read docker (1)')
            ->assertSee('1 of 2 readable')
            ->assertSee('docker · unavailable')
            ->assertDontSee('Every collector on every reporting host was readable');
    }

    #[Test]
    public function a_host_that_stopped_reporting_is_stale_not_effective(): void
    {
        $this->ingest('web-01', now()->subDays(5)->toIso8601String(), [
            'systemd' => ['status' => 'ok', 'items' => 14],
            'packages' => ['status' => 'ok', 'items' => 500],
        ]);

        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($user)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee('0 / 1')
            ->assertSee('1 host(s) stopped reporting')
            ->assertSee('Stale')
            ->assertSee('2 of 2 readable');
    }

    #[Test]
    public function an_inventory_without_collector_status_is_unknown(): void
    {
        $asset = Asset::create([
            'asset_tag' => 'WEB-01',
            'name' => 'web-01',
            'hostname' => 'web-01',
        ]);

        $source = EvidenceSource::create([
            'name' => 'Posture inventory',
            'type' => EvidenceSourceType::Posture,
            'enabled' => false,
            'configuration' => [],
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Completed,
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'job_id' => $job->getKey(),
            'external_id' => 'posture:web-01',
            'asset_id' => $asset->getKey(),
            'evidence_type' => 'posture-inventory',
            'status' => 'unknown',
            'collected_at' => now(),
            'payload' => ['schema' => 'opengrc.posture/v1', 'capturedAt' => now()->toIso8601String()],
            'payload_sha256' => hash('sha256', 'legacy'),
            'idempotency_key' => hash('sha256', 'legacy-key'),
            'ingested_at' => now(),
        ]);

        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($user)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee('Unknown')
            ->assertSee('do not report collector status');
    }

    #[Test]
    public function discovered_records_are_counted_until_someone_reviews_them(): void
    {
        $this->ingest('web-01', now()->toIso8601String(), [
            'systemd' => ['status' => 'ok', 'items' => 1],
        ]);

        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($user)
            ->get(DataPosture::getUrl())
            ->assertOk()
            ->assertSee('Discovered applications')
            ->assertSee('No owner or vendor assigned until someone reviews them')
            ->assertSee('Proposed models')
            ->assertSee('Provenance unverified; approval is a separate decision')
            ->assertSee('2 discovered')
            ->assertSee('1 proposed');
    }

    /**
     * @param  array<string, array<string, mixed>>  $collection
     */
    private function ingest(string $host, string $capturedAt, array $collection): void
    {
        app(PostureInventoryIngestor::class)->ingest([
            'schema' => 'opengrc.posture/v1',
            'tool' => ['name' => 'opengrc-posture', 'version' => '0.1.0'],
            'capturedAt' => $capturedAt,
            'asset' => ['identifier' => $host, 'hostname' => $host],
            'host' => ['hostname' => $host],
            'collection' => $collection,
            'applications' => [
                [
                    'key' => 'app:open-webui',
                    'name' => 'Open WebUI',
                    'kind' => 'data-directory',
                    'confidence' => 75,
                    'evidence' => ['path' => '/root/.open-webui'],
                ],
                [
                    'key' => 'app:ollama',
                    'name' => 'Ollama',
                    'kind' => 'listening-port',
                    'confidence' => 85,
                    'evidence' => ['port' => 11434],
                ],
            ],
            'aiModels' => [
                [
                    'key' => 'ollama:qwen2.5-coder:7b',
                    'name' => 'qwen2.5-coder:7b',
                    'runtime' => 'ollama',
                    'format' => 'gguf',
                    'digest' => 'sha256:abc123',
                    'sizeBytes' => 1000,
                ],
            ],
        ]);
    }
}
