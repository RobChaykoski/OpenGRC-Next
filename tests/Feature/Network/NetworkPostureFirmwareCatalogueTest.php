<?php

namespace Tests\Feature\Network;

use App\Models\EvidenceRecord;
use App\Services\Network\NetworkPostureIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NetworkPostureFirmwareCatalogueTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_catalogue_fills_firmware_facts_at_ingest(): void
    {
        $this->catalogue();

        $document = $this->document();
        $this->withoutDerivedFirmwareFacts($document);

        app(NetworkPostureIngestor::class)->ingest($document);

        $first = $this->firmware('network:edge-fw-01');
        $second = $this->firmware('network:edge-fw-02');

        $this->assertTrue($first['current']);
        $this->assertFalse($first['endOfSupport']);
        $this->assertSame('24.7.11', $first['latestVersion']);
        $this->assertSame(1, $first['catalogue']['version']);
        $this->assertSame('2026-12-04', $first['catalogue']['checkedAt']);

        $this->assertFalse($second['current']);
        $this->assertTrue($second['endOfSupport']);
        $this->assertSame('2024-07-31', $second['eolDate']);
    }

    #[Test]
    public function a_fact_supplied_by_the_collector_wins_over_the_catalogue(): void
    {
        config()->set('network_firmware', [
            'version' => 1,
            'vendors' => [
                'opnsense' => [
                    'series' => [
                        '24.7' => ['latest' => '99.9.9', 'supported' => false, 'checked_at' => '2026-12-04'],
                    ],
                ],
            ],
        ]);

        app(NetworkPostureIngestor::class)->ingest($this->document());

        $first = $this->firmware('network:edge-fw-01');

        $this->assertTrue($first['current']);
        $this->assertFalse($first['endOfSupport']);
        $this->assertSame('24.7.11', $first['latestVersion']);
        // The catalogue metadata is still attached for traceability.
        $this->assertArrayHasKey('catalogue', $first);
    }

    #[Test]
    public function an_unknown_series_leaves_the_firmware_facts_unknown(): void
    {
        config()->set('network_firmware', ['version' => 1, 'vendors' => []]);

        $document = $this->document();
        $this->withoutDerivedFirmwareFacts($document);

        app(NetworkPostureIngestor::class)->ingest($document);

        $first = $this->firmware('network:edge-fw-01');

        $this->assertArrayNotHasKey('current', $first);
        $this->assertArrayNotHasKey('endOfSupport', $first);
        $this->assertSame('24.7.11', $first['version']);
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
                        '24.7' => [
                            'latest' => '24.7.11',
                            'supported' => true,
                            'checked_at' => '2026-12-04',
                        ],
                        '23.1' => [
                            'latest' => '23.1.11',
                            'supported' => false,
                            'eol' => '2024-07-31',
                            'checked_at' => '2026-12-04',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function withoutDerivedFirmwareFacts(array &$document): void
    {
        foreach ($document['devices'] as $index => $device) {
            unset(
                $document['devices'][$index]['facts']['firmware']['current'],
                $document['devices'][$index]['facts']['firmware']['latestVersion'],
                $document['devices'][$index]['facts']['firmware']['endOfSupport'],
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function firmware(string $externalId): array
    {
        $record = EvidenceRecord::query()
            ->where('external_id', $externalId)
            ->where('evidence_type', 'network-posture')
            ->sole();

        return $record->payload['facts']['firmware'];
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
