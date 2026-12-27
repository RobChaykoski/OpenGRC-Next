<?php

namespace Tests\Feature\Stig;

use App\Enums\ControlStatus;
use App\Models\Asset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Stig\StigIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class XccdfIngestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        config(['stig.cci_file' => null, 'stig.cci_controls' => [
            'CCI-001082' => ['SC-2'],
            'CCI-000052' => ['AC-9'],
            'CCI-001310' => ['SI-10'],
        ]]);
    }

    #[Test]
    public function it_writes_one_record_per_target_with_coverage(): void
    {
        $report = $this->ingestor()->ingestXccdfFile($this->path());

        $this->assertSame('xccdf', $report['format']);
        $this->assertSame(2, $report['targets']);
        $this->assertSame(8, $report['checks_seen']);
        $this->assertSame(2, $report['evidence_records_created']);
        $this->assertSame(2, $report['assets_created']);
        $this->assertTrue($report['benchmark_reviewed']);
        $this->assertSame(4, $report['coverage']['benchmark_rules']);
        $this->assertSame(4, $report['coverage']['scanned_rules']);

        $records = EvidenceRecord::query()->orderBy('external_id')->get();

        $this->assertCount(2, $records);
        $this->assertStringEndsWith(':xccdf', $records[0]->external_id);
        $this->assertStringContainsString('ws2022-scan-01', $records[0]->external_id);
        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertSame('xccdf', $records[0]->payload['format']);
        $this->assertEquals(['benchmark_rules' => 4, 'scanned_rules' => 4], $records[0]->payload['coverage']);
        $this->assertSame(1, $records[0]->payload['controls']['SI-10']['failed']);
        $this->assertSame(0, $records[1]->payload['controls']['SI-10']['failed']);
        $this->assertSame(1, $records[1]->payload['controls']['SI-10']['passed']);

        $this->assertSame(2, Asset::query()->count());
        $this->assertTrue(
            EvidenceSource::query()->where('name', 'STIG checklist')->where('enabled', false)->exists()
        );
    }

    #[Test]
    public function re_ingesting_the_same_scan_is_a_no_op(): void
    {
        $this->ingestor()->ingestXccdfFile($this->path());
        $second = $this->ingestor()->ingestXccdfFile($this->path());

        $this->assertSame(0, $second['evidence_records_created']);
        $this->assertSame(2, $second['evidence_records_duplicate']);
        $this->assertSame(2, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $report = $this->ingestor()->ingestXccdfFile($this->path(), true);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(2, $report['targets']);
        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function a_scan_and_a_checklist_for_the_same_host_are_separate_units(): void
    {
        $ingestor = $this->ingestor();

        $ingestor->ingestXccdfFile($this->path());

        $ckl = str_replace(
            ['<HOST_NAME>ws2022-01</HOST_NAME>', '<HOST_IP>10.0.0.21</HOST_IP>', 'ws2022-01.corp.example'],
            ['<HOST_NAME>ws2022-scan-01</HOST_NAME>', '<HOST_IP>10.0.0.21</HOST_IP>', 'ws2022-scan-01.corp.example'],
            (string) file_get_contents(base_path('tests/Fixtures/stig/ws2022-mini.ckl'))
        );

        $ingestor->ingest($ckl, 'ws2022-mini.ckl');

        $this->assertSame(3, EvidenceRecord::query()->count());
        $this->assertSame(2, EvidenceRecord::query()
            ->where('external_id', 'like', 'stig:ws2022-scan-01:%')
            ->count());
    }

    #[Test]
    public function the_command_detects_an_xccdf_file_and_reports_coverage(): void
    {
        $this->artisan('opengrc:stig:ingest', ['path' => $this->path()])
            ->expectsOutputToContain('Coverage: 4 of 4 benchmark rules')
            ->expectsOutputToContain('STIG evidence ingested.')
            ->assertExitCode(0);

        $this->assertSame(2, EvidenceRecord::query()->count());
    }

    #[Test]
    public function the_command_warns_when_the_benchmark_is_not_reviewed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'stig').'.xml';

        file_put_contents($path, str_replace(
            'Microsoft Windows Server 2022 Security Technical Implementation Guide',
            'Some Unreviewed Benchmark',
            (string) file_get_contents($this->path())
        ));

        try {
            $this->artisan('opengrc:stig:ingest', ['path' => $path])
                ->expectsOutputToContain('No reviewed benchmark matches this title')
                ->assertExitCode(0);
        } finally {
            @unlink($path);
        }
    }

    private function ingestor(): StigIngestor
    {
        return app(StigIngestor::class);
    }

    private function path(): string
    {
        return base_path('tests/Fixtures/stig/ws2022-scan.xml');
    }
}
