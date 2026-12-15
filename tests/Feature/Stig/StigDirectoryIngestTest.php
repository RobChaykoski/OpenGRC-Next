<?php

namespace Tests\Feature\Stig;

use App\Models\EvidenceRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StigDirectoryIngestTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $incoming;

    private string $processed;

    private string $failed;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        config(['stig.cci_file' => null, 'stig.cci_controls' => [
            'CCI-001082' => ['SC-2'],
            'CCI-000052' => ['AC-9'],
            'CCI-001310' => ['SI-10'],
        ]]);

        $this->base = storage_path('framework/testing/stig-'.Str::uuid());
        $this->incoming = $this->base.DIRECTORY_SEPARATOR.'incoming';
        $this->processed = $this->base.DIRECTORY_SEPARATOR.'processed';
        $this->failed = $this->base.DIRECTORY_SEPARATOR.'failed';

        File::ensureDirectoryExists($this->incoming);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);

        parent::tearDown();
    }

    #[Test]
    public function it_ingests_checklists_and_scans_and_moves_them_to_processed(): void
    {
        $this->copyFixture('ws2022-mini.ckl');
        $this->copyFixture('ws2022-scan.xml');
        file_put_contents($this->incoming.DIRECTORY_SEPARATOR.'readme.txt', 'not a STIG file');

        $this->artisan('opengrc:stig:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('STIG directory ingest complete')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->incoming.DIRECTORY_SEPARATOR.'ws2022-mini.ckl');
        $this->assertFileDoesNotExist($this->incoming.DIRECTORY_SEPARATOR.'ws2022-scan.xml');
        $this->assertFileExists($this->processed.DIRECTORY_SEPARATOR.'ws2022-mini.ckl');
        $this->assertFileExists($this->processed.DIRECTORY_SEPARATOR.'ws2022-scan.xml');
        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'readme.txt');

        $this->assertSame(3, EvidenceRecord::query()->where('evidence_type', 'stig-checklist')->count());

        $checklist = EvidenceRecord::query()
            ->where('external_id', 'like', 'stig:ws2022-01:%')
            ->sole();
        $this->assertNull($checklist->payload['origin']);

        $scan = EvidenceRecord::query()
            ->where('external_id', 'like', 'stig:ws2022-scan-01:%:xccdf')
            ->sole();
        $this->assertSame('scan', $scan->payload['origin']);
    }

    #[Test]
    public function a_dry_run_does_not_write_or_move(): void
    {
        $this->copyFixture('ws2022-mini.ckl');

        $this->artisan('opengrc:stig:ingest:dir', array_merge($this->commandOptions(), ['--dry-run' => true]))
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'ws2022-mini.ckl');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_malformed_file_is_moved_to_failed_with_an_error_sidecar(): void
    {
        file_put_contents($this->incoming.DIRECTORY_SEPARATOR.'bad.ckl', '<');

        $this->artisan('opengrc:stig:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('bad.ckl')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->incoming.DIRECTORY_SEPARATOR.'bad.ckl');
        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'bad.ckl');
        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'bad.ckl.error.txt');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function an_oversized_file_is_rejected_without_being_parsed(): void
    {
        config()->set('stig.ingest.max_bytes', 8);
        $this->copyFixture('ws2022-mini.ckl');

        $this->artisan('opengrc:stig:ingest:dir', $this->commandOptions())
            ->assertFailed();

        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'ws2022-mini.ckl');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_symlink_in_the_drop_folder_is_skipped(): void
    {
        $target = $this->base.DIRECTORY_SEPARATOR.'target.ckl';
        copy(base_path('tests/Fixtures/stig/ws2022-mini.ckl'), $target);

        if (! @symlink($target, $this->incoming.DIRECTORY_SEPARATOR.'link.ckl')) {
            $this->markTestSkipped('This platform does not allow file symlinks for the test user.');
        }

        $this->artisan('opengrc:stig:ingest:dir', $this->commandOptions())
            ->assertSuccessful();

        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'link.ckl');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_missing_incoming_directory_is_a_no_op(): void
    {
        File::deleteDirectory($this->incoming);

        $this->artisan('opengrc:stig:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('nothing to do')
            ->assertSuccessful();
    }

    #[Test]
    public function an_invalid_origin_is_rejected_before_touching_the_file(): void
    {
        $this->copyFixture('ws2022-mini.ckl');

        $this->artisan('opengrc:stig:ingest:dir', array_merge($this->commandOptions(), ['--origin' => 'other']))
            ->expectsOutputToContain('Origin must be manual or scan')
            ->assertFailed();

        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'ws2022-mini.ckl');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    /**
     * @return array<string, string>
     */
    private function commandOptions(): array
    {
        return [
            '--path' => $this->incoming,
            '--processed' => $this->processed,
            '--failed' => $this->failed,
        ];
    }

    private function copyFixture(string $name): void
    {
        copy(
            base_path('tests/Fixtures/stig/'.$name),
            $this->incoming.DIRECTORY_SEPARATOR.$name,
        );
    }
}
