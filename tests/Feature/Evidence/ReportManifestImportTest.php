<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Models\Asset;
use App\Models\Control;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Evidence\Report\ReportManifestImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use JsonException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportManifestImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $temporaryFiles = [];

    /** @var array<int, string> */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }

        parent::tearDown();
    }

    #[Test]
    public function the_command_imports_a_hash_verified_manifest_and_links_it_to_a_control_and_asset(): void
    {
        $control = Control::factory()->create(['code' => 'A.8.16']);
        $asset = Asset::factory()->create(['name' => 'edge-fw-01', 'asset_tag' => 'FW-001']);

        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
            '--control' => 'A.8.16',
            '--asset' => 'edge-fw-01',
            '--source' => 'OPNsense reporting',
            '--artifacts-dir' => base_path('tests/Fixtures/report'),
        ])->assertSuccessful();

        $record = EvidenceRecord::query()->sole();
        $source = EvidenceSource::query()->sole();

        $this->assertSame('report-manifest:01JGF7B2X9Z8M3N5P7Q1R2S3T4', $record->external_id);
        $this->assertSame(ReportManifestImporter::EVIDENCE_TYPE, $record->evidence_type);
        $this->assertSame(ControlStatus::Unknown, $record->status);
        $this->assertSame($control->getKey(), $record->control_id);
        $this->assertSame($asset->getKey(), $record->asset_id);
        $this->assertSame('firewall-rule-audit', $record->payload['report_type']);
        $this->assertSame('Europe/Berlin', $record->payload['period']['display_timezone']);
        $this->assertSame('opnsense-reporting', $record->payload['generator']['name']);
        $this->assertSame('opnsense-firewall-rule-audit', $record->payload['template']['name']);
        $this->assertSame('html', $record->payload['artifacts'][0]['format']);
        $this->assertSame('artifacts/report.html', $record->payload['artifacts'][0]['path']);
        $this->assertTrue($record->payload['redaction']['applied']);
        $this->assertTrue($record->payload['verification']['manifest_hash_verified']);
        $this->assertSame('medium', $record->payload['verification']['confidence']);
        $this->assertTrue($record->payload['verification']['artifacts_verified']);
        $this->assertSame($this->fixtureHash(), $record->payload['verification']['manifest_sha256']);

        $encoded = (string) json_encode($record->payload);

        foreach (['must not be stored', 'must-not-be-stored', 'raw_config', 'firewall_rules'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $encoded);
        }

        $this->assertSame(EvidenceSourceType::ReportManifest, $source->type);
        $this->assertFalse($source->enabled);

        $job = EvidenceJob::query()->sole();
        $this->assertSame(EvidenceJobStatus::Completed, $job->status);
        $this->assertSame(1, $job->records_seen);
        $this->assertSame(1, $job->records_created);
    }

    #[Test]
    public function importing_the_same_report_id_twice_is_a_duplicate(): void
    {
        $this->importFixture();

        $this->importFixture();

        $this->assertSame(1, EvidenceRecord::query()->count());
        $this->assertSame(1, (int) EvidenceJob::query()->latest('id')->first()?->records_duplicate);
    }

    #[Test]
    public function a_wrong_manifest_hash_is_rejected_without_writing_anything(): void
    {
        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $this->fixturePath(),
            '--sha256' => str_repeat('a', 64),
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
    }

    #[Test]
    public function an_unhashed_manifest_requires_an_explicit_opt_out(): void
    {
        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $this->fixturePath(),
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());

        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $this->fixturePath(),
            '--allow-unhashed' => true,
        ])->assertSuccessful();

        $record = EvidenceRecord::query()->sole();

        $this->assertFalse($record->payload['verification']['manifest_hash_verified']);
        $this->assertSame('low', $record->payload['verification']['confidence']);
        $this->assertNull($record->payload['verification']['artifacts_verified']);
    }

    #[Test]
    public function a_dry_run_validates_without_writing(): void
    {
        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
    }

    #[Test]
    public function an_artifact_hash_mismatch_is_rejected_without_writing(): void
    {
        $directory = $this->temporaryDirectory();
        mkdir($directory.DIRECTORY_SEPARATOR.'artifacts', 0777, true);
        file_put_contents($directory.DIRECTORY_SEPARATOR.'artifacts/report.html', 'tampered');
        copy(
            base_path('tests/Fixtures/report/artifacts/rules.csv'),
            $directory.DIRECTORY_SEPARATOR.'artifacts/rules.csv'
        );

        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
            '--artifacts-dir' => $directory,
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function an_unknown_schema_is_rejected(): void
    {
        $manifest = $this->fixture();
        $manifest['schema'] = 'opengrc.report-manifest/v2';
        $path = $this->temporaryManifest($manifest);

        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function an_unsafe_artifact_path_is_rejected(): void
    {
        $manifest = $this->fixture();
        $manifest['artifacts'][0]['path'] = '../outside.html';
        $path = $this->temporaryManifest($manifest);

        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function redaction_must_be_applied(): void
    {
        $manifest = $this->fixture();
        $manifest['redaction']['applied'] = false;
        $path = $this->temporaryManifest($manifest);

        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    private function importFixture(): void
    {
        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
            '--artifacts-dir' => base_path('tests/Fixtures/report'),
        ])->assertSuccessful();
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        try {
            $decoded = json_decode((string) file_get_contents($this->fixturePath()), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->fail('The report manifest fixture is not valid JSON: '.$exception->getMessage());
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function fixturePath(): string
    {
        return base_path('tests/Fixtures/report/opnsense-firewall-audit-manifest.json');
    }

    private function fixtureHash(): string
    {
        return (string) hash_file('sha256', $this->fixturePath());
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function temporaryManifest(array $manifest): string
    {
        $path = tempnam(sys_get_temp_dir(), 'report-manifest-');

        if ($path === false) {
            $this->fail('Could not create a temporary report manifest.');
        }

        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'report-manifest-'.bin2hex(random_bytes(6));
        mkdir($directory, 0777, true);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
