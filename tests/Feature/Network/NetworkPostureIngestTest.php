<?php

namespace Tests\Feature\Network;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\Asset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Network\NetworkPostureIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NetworkPostureIngestTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_stores_one_evidence_record_and_a_proposed_asset_per_device(): void
    {
        $report = app(NetworkPostureIngestor::class)->ingest($this->document());

        $this->assertSame(2, $report['devices_seen']);
        $this->assertSame(2, $report['assets_created']);
        $this->assertSame(2, $report['evidence_records_created']);
        $this->assertFalse($report['no_devices']);

        $source = EvidenceSource::query()->where('name', 'Network posture')->sole();

        $this->assertSame(EvidenceSourceType::NetworkPosture, $source->type);
        $this->assertFalse($source->enabled);

        $first = Asset::query()->where('hostname', 'edge-fw-01')->sole();

        $this->assertSame('10.0.10.1', $first->ip_address);
        $this->assertSame('opnsense', $first->manufacturer);
        $this->assertSame('Network Equipment', $first->assetType?->name);
        $this->assertStringContainsString('Review the owner', (string) $first->notes);

        $records = EvidenceRecord::query()
            ->where('evidence_type', 'network-posture')
            ->orderBy('external_id')
            ->get();

        $this->assertCount(2, $records);
        $this->assertSame('network:edge-fw-01', $records[0]->external_id);
        $this->assertSame($first->getKey(), $records[0]->asset_id);
        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertFalse($records[0]->payload['facts']['management']['telnetEnabled']);
        $this->assertSame('opengrc.network-posture/v1', $records[0]->payload['schema']);
        $this->assertSame('opengrc-network-posture', $records[0]->payload['collector']['name']);
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $report = app(NetworkPostureIngestor::class)->ingest($this->document(), true);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(2, $report['devices_seen']);
        $this->assertSame(2, $report['assets_created']);
        $this->assertSame(0, $report['evidence_records_created']);

        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
    }

    #[Test]
    public function re_ingesting_the_same_capture_deduplicates_and_a_new_capture_appends(): void
    {
        $ingestor = app(NetworkPostureIngestor::class);

        $ingestor->ingest($this->document());
        $second = $ingestor->ingest($this->document());

        $this->assertSame(0, $second['evidence_records_created']);
        $this->assertSame(2, $second['evidence_records_duplicate']);
        $this->assertSame(2, EvidenceRecord::query()->count());

        $document = $this->document();
        $document['capturedAt'] = '2026-12-04T10:00:00Z';
        $document['devices'][0]['lastSeenAt'] = '2026-12-04T09:58:00Z';
        $document['devices'][1]['lastSeenAt'] = '2026-12-04T09:56:00Z';

        $third = $ingestor->ingest($document);

        $this->assertSame(2, $third['evidence_records_created']);
        $this->assertSame(4, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_document_with_no_devices_is_recorded_as_unknown_not_as_clean(): void
    {
        $document = $this->document();
        $document['devices'] = [];

        $report = app(NetworkPostureIngestor::class)->ingest($document);

        $this->assertTrue($report['no_devices']);
        $this->assertSame(1, $report['evidence_records_created']);

        $record = EvidenceRecord::query()->sole();

        $this->assertSame('network:inventory', $record->external_id);
        $this->assertSame('no_devices', $record->payload['reason']);
        $this->assertSame(ControlStatus::Unknown, $record->status);
    }

    #[Test]
    public function a_duplicate_hostname_in_one_document_is_skipped(): void
    {
        $document = $this->document();
        $document['devices'][] = $document['devices'][0];

        $report = app(NetworkPostureIngestor::class)->ingest($document);

        $this->assertSame(2, $report['devices_seen']);
        $this->assertSame(1, $report['devices_duplicate']);
        $this->assertSame(2, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_management_address_is_not_used_to_guess_an_existing_asset(): void
    {
        $asset = Asset::query()->create([
            'asset_tag' => 'FW-CORE',
            'name' => 'Core firewall',
            'ip_address' => '10.0.10.1',
        ]);

        $report = app(NetworkPostureIngestor::class)->ingest($this->document());

        // The address is recorded on a new proposed asset; the existing asset is
        // not silently claimed by an unreviewed IP match.
        $this->assertSame(2, $report['assets_created']);
        $this->assertNotSame(
            $asset->getKey(),
            EvidenceRecord::query()->where('external_id', 'network:edge-fw-01')->value('asset_id')
        );
        $this->assertSame(
            '10.0.10.1',
            Asset::query()->where('hostname', 'edge-fw-01')->value('ip_address')
        );
    }

    #[Test]
    public function it_rejects_an_unknown_schema_before_writing(): void
    {
        $document = $this->document();
        $document['schema'] = 'opengrc.network-posture/v2';

        $this->expectException(InvalidArgumentException::class);

        app(NetworkPostureIngestor::class)->ingest($document);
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
