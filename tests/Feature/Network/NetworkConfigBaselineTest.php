<?php

namespace Tests\Feature\Network;

use App\Models\NetworkConfigBaseline;
use App\Models\User;
use App\Services\Network\NetworkPostureIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NetworkConfigBaselineTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function approving_the_latest_capture_records_a_baseline(): void
    {
        $approver = User::factory()->create();

        app(NetworkPostureIngestor::class)->ingest($this->document());

        $this->artisan('opengrc:network:baseline:approve', [
            'device' => 'edge-fw-01',
            '--note' => 'Initial build',
            '--user' => (string) $approver->getKey(),
        ])->assertSuccessful();

        $baseline = NetworkConfigBaseline::query()->sole();

        $this->assertSame('network:edge-fw-01', $baseline->external_id);
        $this->assertSame($approver->getKey(), $baseline->approved_by);
        $this->assertSame('Initial build', $baseline->note);
        $this->assertStringNotContainsString('sha256:', $baseline->config_hash);
        $this->assertSame(64, strlen($baseline->config_hash));
        $this->assertNotNull($baseline->approved_at);
    }

    #[Test]
    public function approving_twice_updates_the_same_baseline(): void
    {
        app(NetworkPostureIngestor::class)->ingest($this->document());

        $this->artisan('opengrc:network:baseline:approve', ['device' => 'edge-fw-01'])->assertSuccessful();
        $this->artisan('opengrc:network:baseline:approve', ['device' => 'network:edge-fw-01', '--note' => 'Rebuild'])->assertSuccessful();

        $this->assertSame(1, NetworkConfigBaseline::query()->count());
        $this->assertSame('Rebuild', NetworkConfigBaseline::query()->sole()->note);
    }

    #[Test]
    public function approving_a_device_without_a_capture_fails(): void
    {
        $this->artisan('opengrc:network:baseline:approve', ['device' => 'missing-fw'])
            ->expectsOutputToContain('No network-posture capture')
            ->assertFailed();

        $this->assertSame(0, NetworkConfigBaseline::query()->count());
    }

    #[Test]
    public function the_list_command_shows_the_approved_baseline(): void
    {
        app(NetworkPostureIngestor::class)->ingest($this->document());
        $this->artisan('opengrc:network:baseline:approve', ['device' => 'edge-fw-01'])->assertSuccessful();

        $this->artisan('opengrc:network:baseline:list')
            ->expectsOutputToContain('network:edge-fw-01')
            ->assertSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/network-posture/opnsense.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }
}
