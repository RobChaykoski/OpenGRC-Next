<?php

namespace Tests\Feature\Patch;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\FindingStatus;
use App\Models\Asset;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Models\Standard;
use App\Services\Evidence\ControlValidator;
use App\Services\Patch\NessusIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NessusIngestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
    }

    #[Test]
    public function it_writes_one_record_per_host_with_severity_counts(): void
    {
        $report = $this->ingestor()->ingestFile($this->path());

        $this->assertSame('nessus', $report['format']);
        $this->assertSame(2, $report['hosts']);
        $this->assertSame(8, $report['items']);
        $this->assertSame(1, $report['counts']['critical']);
        $this->assertSame(1, $report['counts']['high']);
        $this->assertSame(3, $report['counts']['medium']);
        $this->assertSame(2, $report['evidence_records_created']);
        $this->assertSame(2, $report['assets_created']);

        $source = EvidenceSource::query()->where('name', 'Nessus patch scan')->sole();

        $this->assertSame(EvidenceSourceType::Nessus, $source->type);
        $this->assertFalse($source->enabled);

        $records = EvidenceRecord::query()->orderBy('external_id')->get();

        $this->assertCount(2, $records);
        $this->assertSame('nessus:win-01', $records[0]->external_id);
        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertSame(1, $records[0]->payload['counts']['critical']);
        $this->assertSame(['100001'], $records[0]->payload['plugins']['critical']);
        $this->assertSame(0, $records[1]->payload['counts']['critical']);
        $this->assertSame(0, $records[1]->payload['counts']['high']);

        $this->assertSame('10.0.0.51', Asset::query()->where('hostname', 'win-01')->value('ip_address'));
        $this->assertTrue(EvidenceRecord::query()->first()->payload['source_file']['stored']);
    }

    #[Test]
    public function re_ingesting_the_same_scan_is_a_no_op(): void
    {
        $this->ingestor()->ingestFile($this->path());
        $second = $this->ingestor()->ingestFile($this->path());

        $this->assertSame(0, $second['evidence_records_created']);
        $this->assertSame(2, $second['evidence_records_duplicate']);
        $this->assertSame(2, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $report = $this->ingestor()->ingestFile($this->path(), true);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(2, $report['hosts']);
        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function it_imports_a_si_2_rule_and_opens_a_finding_for_a_dirty_host_only(): void
    {
        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);
        Control::factory()->create(['code' => 'SI-2', 'standard_id' => $standard->getKey()]);

        $this->artisan('opengrc:nessus:rules:import')->assertSuccessful();

        $rule = ControlValidationRule::query()->where('enabled', true)->sole();

        $this->assertSame('NESSUS-PATCH-SI-2', data_get($rule->definition, 'check'));
        $this->assertSame('nessus-patch', data_get($rule->definition, 'match.evidence_type'));
        $this->assertSame('counts.critical', data_get($rule->definition, 'assert.0.path'));

        $this->ingestor()->ingestFile($this->path());

        $run = app(ControlValidator::class)->validateAll();

        $this->assertSame(2, $run->validations);
        $this->assertSame(1, $run->failed);
        $this->assertSame(1, $run->effective);
        $this->assertSame(1, $run->findingsOpened);

        $finding = Finding::query()->sole();

        $this->assertSame('win-01', $finding->asset?->hostname);
        $this->assertSame(FindingStatus::Open, $finding->status);

        $clean = ControlValidation::query()
            ->where('rule_id', $rule->getKey())
            ->where('asset_identifier', 'nessus:win-02')
            ->sole();

        $this->assertSame(ControlStatus::Effective, $clean->status);
    }

    #[Test]
    public function the_rules_import_is_idempotent_and_reports_a_missing_standard(): void
    {
        $this->artisan('opengrc:nessus:rules:import')->assertFailed();

        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);
        Control::factory()->create(['code' => 'SI-2', 'standard_id' => $standard->getKey()]);

        $this->artisan('opengrc:nessus:rules:import')->assertSuccessful();
        $this->artisan('opengrc:nessus:rules:import')
            ->expectsOutputToContain('Nessus rules imported')
            ->assertSuccessful();

        $this->assertSame(1, ControlValidationRule::query()->count());
    }

    #[Test]
    public function the_command_reports_the_scan_and_writes_evidence(): void
    {
        $this->artisan('opengrc:nessus:ingest', ['path' => $this->path()])
            ->expectsOutputToContain('Nessus scan ingested.')
            ->assertExitCode(0);

        $this->assertSame(2, EvidenceRecord::query()->count());
    }

    private function ingestor(): NessusIngestor
    {
        return app(NessusIngestor::class);
    }

    private function path(): string
    {
        return base_path('tests/Fixtures/nessus/patch-scan.nessus');
    }
}
