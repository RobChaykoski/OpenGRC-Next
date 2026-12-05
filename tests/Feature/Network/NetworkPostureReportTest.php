<?php

namespace Tests\Feature\Network;

use App\Models\CanonicalControl;
use App\Models\Control;
use App\Models\Standard;
use App\Services\Evidence\ControlValidator;
use App\Services\Network\NetworkConfigBaselineService;
use App\Services\Network\NetworkPostureIngestor;
use App\Services\Network\NetworkPostureReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NetworkPostureReportTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_lists_each_device_with_its_latest_capture_and_failures(): void
    {
        $this->seedCatalogue();
        app(NetworkPostureIngestor::class)->ingest($this->document());
        app(ControlValidator::class)->validateAll();

        $report = app(NetworkPostureReport::class)->build();
        $devices = collect($report['devices'])->keyBy('identifier');

        $this->assertCount(2, $report['devices']);
        $this->assertSame(2, $report['summary']['fresh']);
        $this->assertSame(0, $report['summary']['stale']);
        $this->assertSame(0, $report['summary']['unreachable']);
        $this->assertSame(13, $report['summary']['failingChecks']);
        $this->assertSame(1, $report['summary']['failingDevices']);

        $this->assertSame(0, $devices['edge-fw-01']['failing']);
        $this->assertSame(13, $devices['edge-fw-02']['failing']);
        $this->assertSame('24.7.11', $devices['edge-fw-01']['osVersion']);
        $this->assertSame('opnsense', $devices['edge-fw-01']['vendor']);

        $telnet = collect($report['failures'])->firstWhere('check', 'NET-MGMT-001');

        $this->assertNotNull($telnet);
        $this->assertSame('CM-6', $telnet['control']);
        $this->assertSame(['edge-fw-02'], $telnet['devices']);
    }

    #[Test]
    public function a_fixed_device_leaves_the_failure_list(): void
    {
        $this->seedCatalogue();

        $ingestor = app(NetworkPostureIngestor::class);
        $validator = app(ControlValidator::class);

        $ingestor->ingest($this->document());
        $validator->validateAll();

        $document = $this->document();
        $document['capturedAt'] = now()->addHour()->toIso8601ZuluString();
        $document['devices'][1]['lastSeenAt'] = now()->addHour()->toIso8601ZuluString();
        $document['devices'][1]['facts'] = $document['devices'][0]['facts'];

        $ingestor->ingest($document);
        $validator->validateAll();

        $report = app(NetworkPostureReport::class)->build();

        $this->assertSame(0, $report['summary']['failingChecks']);
        $this->assertSame(0, $report['summary']['failingDevices']);
        $this->assertCount(2, $report['devices']);
    }

    #[Test]
    public function an_unreadable_collector_and_an_unreachable_device_are_visible(): void
    {
        $this->seedCatalogue();

        $document = $this->document();
        $document['devices'][0]['reachable'] = false;
        $document['devices'][1]['collection']['ssh'] = ['status' => 'unavailable', 'reason' => 'disabled'];

        app(NetworkPostureIngestor::class)->ingest($document);
        app(ControlValidator::class)->validateAll();

        $report = app(NetworkPostureReport::class)->build();
        $devices = collect($report['devices'])->keyBy('identifier');

        $this->assertFalse($devices['edge-fw-01']['reachable']);
        $this->assertContains('ssh', $devices['edge-fw-02']['unreadable']);
        $this->assertSame(1, $report['summary']['unreachable']);
        $this->assertSame(1, $report['summary']['unreadableCollectors']);
    }

    #[Test]
    public function a_changed_config_hash_is_reported_as_drift(): void
    {
        $this->seedCatalogue();

        $ingestor = app(NetworkPostureIngestor::class);
        $document = $this->document();
        $ingestor->ingest($document);

        app(NetworkConfigBaselineService::class)->approve('edge-fw-01');

        $document['capturedAt'] = now()->addHour()->toIso8601ZuluString();
        $document['devices'][0]['lastSeenAt'] = now()->addHour()->toIso8601ZuluString();
        $document['devices'][0]['config']['hash'] = 'sha256:'.str_repeat('b', 64);

        $ingestor->ingest($document);

        $report = app(NetworkPostureReport::class)->build();
        $devices = collect($report['devices'])->keyBy('identifier');

        $this->assertTrue($devices['edge-fw-01']['drift']);
        $this->assertNotNull($devices['edge-fw-01']['baselineApprovedAt']);
        $this->assertNull($devices['edge-fw-02']['drift']);
        $this->assertSame(1, $report['summary']['drifting']);
        $this->assertSame(1, $report['summary']['unbaselined']);
    }

    private function seedCatalogue(): void
    {
        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);

        $outcome = CanonicalControl::query()->create([
            'code' => 'CTRL-NET-002',
            'name' => 'Network device hardening',
            'priority' => 1,
            'frequency' => 'weekly',
        ]);

        foreach (['CM-6', 'CM-3', 'SC-8', 'AC-17', 'IA-5', 'IA-2', 'AU-2', 'AU-8', 'SC-7', 'SI-2'] as $code) {
            Control::factory()
                ->create(['code' => $code, 'standard_id' => $standard->getKey()])
                ->canonicalOutcomes()
                ->attach($outcome->getKey(), ['source' => 'config']);
        }

        $this->artisan('opengrc:network:rules:import')->assertSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $document = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/network-posture/opnsense.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $document['capturedAt'] = now()->toIso8601ZuluString();

        foreach ($document['devices'] as $index => $device) {
            $document['devices'][$index]['lastSeenAt'] = now()->subMinutes($index + 1)->toIso8601ZuluString();
        }

        return $document;
    }
}
