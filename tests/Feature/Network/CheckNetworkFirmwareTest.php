<?php

namespace Tests\Feature\Network;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckNetworkFirmwareTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_reports_current_outdated_unsupported_and_unknown_devices(): void
    {
        $this->catalogue();

        $this->record('network:fw-current', '24.7.11', '24.7');
        $this->record('network:fw-old', '24.7.9', '24.7');
        $this->record('network:fw-eol', '23.1.1', '23.1');
        $this->record('network:fw-unknown', '22.7.1', '22.7');

        Artisan::call('opengrc:network:firmware:check');
        $output = Artisan::output();

        $this->assertStringContainsString('fw-old', $output, $output);
        $this->assertStringContainsString('outdated', $output, $output);
        $this->assertStringContainsString('fw-eol', $output, $output);
        $this->assertStringContainsString('unsupported', $output, $output);
        $this->assertStringContainsString('fw-unknown', $output, $output);
        $this->assertStringContainsString('22.7', $output, $output);
    }

    #[Test]
    public function the_json_summary_counts_each_state(): void
    {
        $this->catalogue();

        $this->record('network:fw-current', '24.7.11', '24.7');
        $this->record('network:fw-old', '24.7.9', '24.7');
        $this->record('network:fw-eol', '23.1.1', '23.1');
        $this->record('network:fw-unknown', '22.7.1', '22.7');

        Artisan::call('opengrc:network:firmware:check', ['--json' => true]);

        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(4, $payload['summary']['devices']);
        $this->assertSame(1, $payload['summary']['current']);
        $this->assertSame(1, $payload['summary']['outdated']);
        $this->assertSame(1, $payload['summary']['unsupported']);
        $this->assertSame(1, $payload['summary']['unknown']);
        $this->assertContains('opnsense 22.7', $payload['summary']['missing_series']);
    }

    #[Test]
    public function an_empty_estate_says_so(): void
    {
        Artisan::call('opengrc:network:firmware:check');

        $this->assertStringContainsString('No network posture captures yet.', Artisan::output());
    }

    private function catalogue(): void
    {
        config()->set('network_firmware', [
            'version' => 1,
            'updated_at' => '2026-12-01',
            'vendors' => [
                'opnsense' => [
                    'source' => 'https://example.test/opnsense',
                    'series' => [
                        '24.7' => ['latest' => '24.7.11', 'supported' => true, 'checked_at' => '2026-12-04'],
                        '23.1' => ['latest' => '23.1.11', 'supported' => false, 'eol' => '2024-07-31', 'checked_at' => '2026-12-04'],
                    ],
                ],
            ],
        ]);
    }

    private function record(string $externalId, string $version, string $series): void
    {
        $source = EvidenceSource::query()->firstOrCreate(
            ['name' => 'Network posture'],
            ['type' => EvidenceSourceType::NetworkPosture, 'enabled' => false, 'configuration' => []],
        );

        EvidenceRecord::query()->create([
            'source_id' => $source->getKey(),
            'external_id' => $externalId,
            'evidence_type' => 'network-posture',
            'status' => ControlStatus::Unknown,
            'collected_at' => now(),
            'payload' => [
                'identity' => ['hostname' => Str::after($externalId, 'network:'), 'vendor' => 'opnsense'],
                'facts' => ['firmware' => ['version' => $version, 'series' => $series]],
            ],
            'payload_sha256' => hash('sha256', $externalId),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);
    }
}
