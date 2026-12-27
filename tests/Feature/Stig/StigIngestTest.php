<?php

namespace Tests\Feature\Stig;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\Asset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Stig\StigIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StigIngestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        // Pin the mapping for the fixture instead of depending on the shipped
        // seed, so a reviewed change to config/stig.php does not break the test.
        config(['stig.cci_file' => null, 'stig.cci_controls' => [
            'CCI-001082' => ['SC-2'],
            'CCI-000052' => ['AC-9'],
            'CCI-001310' => ['SI-10'],
        ]]);
    }

    #[Test]
    public function it_stores_one_unknown_evidence_record_and_a_proposed_asset(): void
    {
        $report = $this->ingestor()->ingestFile($this->path());

        $this->assertSame(6, $report['checks_seen']);
        $this->assertSame(3, $report['controls_linked']);
        $this->assertSame(2, $report['checks_linked']);
        $this->assertSame(4, $report['checks_unlinked']);
        $this->assertSame(1, $report['assets_created']);
        $this->assertSame(1, $report['evidence_records_created']);

        $source = EvidenceSource::query()->where('name', 'STIG checklist')->sole();

        $this->assertSame(EvidenceSourceType::Stig, $source->type);
        $this->assertFalse($source->enabled);

        $asset = Asset::query()->where('hostname', 'ws2022-01')->sole();

        $this->assertSame('10.0.0.21', $asset->ip_address);
        $this->assertStringContainsString('Review the owner', (string) $asset->notes);

        $record = EvidenceRecord::query()->sole();

        $this->assertSame(ControlStatus::Unknown, $record->status);
        $this->assertSame($source->getKey(), $record->source_id);
        $this->assertSame($asset->getKey(), $record->asset_id);
        $this->assertSame(
            'stig:ws2022-01:windows-server-2022-security-technical-implementation-guide:2-1',
            $record->external_id
        );
        $this->assertSame('opengrc.stig/v1', $record->payload['schema']);
        $this->assertCount(6, $record->payload['checks']);
        $this->assertSame('not_a_finding', $record->payload['checks'][0]['status']);
    }

    #[Test]
    public function it_records_per_control_summaries_that_a_rule_can_evaluate(): void
    {
        $this->ingestor()->ingestFile($this->path());

        $payload = EvidenceRecord::query()->sole()->payload;

        $this->assertEquals(
            ['failed' => 0, 'not_applicable' => 0, 'passed' => 1, 'unknown' => 0],
            $payload['controls']['AC-9']
        );
        $this->assertSame(1, $payload['controls']['SC-2']['passed']);
        $this->assertSame(1, $payload['controls']['SI-10']['failed']);

        $this->assertSame(2, $payload['counts']['not_a_finding']);
        $this->assertSame(1, $payload['counts']['open']);
        $this->assertSame(1, $payload['counts']['not_applicable']);
        $this->assertSame(1, $payload['counts']['not_reviewed']);
        $this->assertSame(1, $payload['counts']['unknown']);
    }

    #[Test]
    public function unmapped_ccis_are_counted_and_never_guessed(): void
    {
        $this->ingestor()->ingestFile($this->path());

        $unlinked = EvidenceRecord::query()->sole()->payload['unlinked'];

        $this->assertSame(4, $unlinked['checks']);
        $this->assertSame(3, $unlinked['cci_count']);
        $this->assertContains('CCI-999999', $unlinked['ccis']);
        $this->assertContains('CCI-003796', $unlinked['ccis']);
        $this->assertContains('CCI-000206', $unlinked['ccis']);
    }

    #[Test]
    public function it_archives_the_source_file_by_hash(): void
    {
        $this->ingestor()->ingestFile($this->path());

        $sha256 = hash('sha256', (string) file_get_contents($this->path()));

        Storage::disk('private')->assertExists('stig/ckl/'.$sha256.'.ckl');

        $this->assertTrue(EvidenceRecord::query()->sole()->payload['source_file']['stored']);
        $this->assertSame($sha256, EvidenceRecord::query()->sole()->payload['source_file']['sha256']);
    }

    #[Test]
    public function re_ingesting_the_same_content_is_a_no_op(): void
    {
        $this->ingestor()->ingestFile($this->path());
        $second = $this->ingestor()->ingestFile($this->path());

        $this->assertSame(0, $second['evidence_records_created']);
        $this->assertSame(1, $second['evidence_records_duplicate']);
        $this->assertSame(1, EvidenceRecord::query()->count());
        $this->assertSame(1, Asset::query()->count());
    }

    #[Test]
    public function a_new_capture_appends_a_record(): void
    {
        $this->ingestor()->ingestFile($this->path());

        $xml = str_replace(
            ['2026-11-30T14:05:00Z', '<STATUS>Open</STATUS>'],
            ['2026-12-01T09:00:00Z', '<STATUS>NotAFinding</STATUS>'],
            (string) file_get_contents($this->path())
        );

        $report = $this->ingestor()->ingest($xml, 'ws2022-mini.ckl');

        $this->assertSame(1, $report['evidence_records_created']);
        $this->assertSame(2, EvidenceRecord::query()->count());

        $latest = EvidenceRecord::query()->orderByDesc('id')->firstOrFail();

        $this->assertSame(0, $latest->payload['controls']['SI-10']['failed']);
        $this->assertSame(1, $latest->payload['controls']['SI-10']['passed']);
    }

    #[Test]
    public function a_combined_checklist_with_two_benchmarks_writes_one_record_per_benchmark(): void
    {
        $report = $this->ingestor()->ingestFile(
            base_path('tests/Fixtures/stig/ws2022-multi-stig.ckl')
        );

        $this->assertSame(2, $report['evidence_records_created']);
        $this->assertSame(2, $report['checks_seen']);
        $this->assertSame(2, $report['controls_linked']);
        $this->assertFalse($report['benchmark_reviewed']);
        $this->assertCount(2, $report['records']);

        $this->assertSame(2, EvidenceRecord::query()->count());
        $this->assertSame(1, Asset::query()->count());

        $externalIds = EvidenceRecord::query()->orderBy('id')->pluck('external_id')->all();

        $this->assertSame([
            'stig:ws2022-multi:windows-server-2022-security-technical-implementation-guide:2-1',
            'stig:ws2022-multi:microsoft-defender-antivirus-security-technical-implementation-guide:1-4',
        ], $externalIds);
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $report = $this->ingestor()->ingestFile($this->path(), true);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(6, $report['checks_seen']);
        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function an_invalid_checklist_leaves_no_rows_behind(): void
    {
        try {
            $this->ingestor()->ingest('<CHECKLIST><ASSET></ASSET></CHECKLIST>', 'broken.ckl');
            $this->fail('Expected the parser to reject the checklist.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
        $this->assertSame(0, Asset::query()->count());
    }

    #[Test]
    public function the_command_reports_and_writes_evidence(): void
    {
        $this->artisan('opengrc:stig:ingest', ['path' => $this->path()])
            ->expectsOutputToContain('STIG evidence ingested.')
            ->assertExitCode(0);

        $this->assertSame(1, EvidenceRecord::query()->count());
    }

    #[Test]
    public function the_command_fails_clearly_when_the_file_is_missing(): void
    {
        $this->artisan('opengrc:stig:ingest', ['path' => base_path('tests/Fixtures/stig/missing.ckl')])
            ->expectsOutputToContain('No STIG file at')
            ->assertExitCode(1);
    }

    private function ingestor(): StigIngestor
    {
        return app(StigIngestor::class);
    }

    private function path(): string
    {
        return base_path('tests/Fixtures/stig/ws2022-mini.ckl');
    }
}
