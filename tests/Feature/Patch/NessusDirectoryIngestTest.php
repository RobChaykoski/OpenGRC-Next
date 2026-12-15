<?php

namespace Tests\Feature\Patch;

use App\Models\EvidenceRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NessusDirectoryIngestTest extends TestCase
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

        $this->base = storage_path('framework/testing/nessus-'.Str::uuid());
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
    public function it_ingests_a_scan_and_moves_it_to_processed(): void
    {
        $this->copyFixture('patch-scan.nessus');
        file_put_contents($this->incoming.DIRECTORY_SEPARATOR.'readme.txt', 'not a Nessus scan');

        $this->artisan('opengrc:nessus:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('Nessus directory ingest complete')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->incoming.DIRECTORY_SEPARATOR.'patch-scan.nessus');
        $this->assertFileExists($this->processed.DIRECTORY_SEPARATOR.'patch-scan.nessus');
        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'readme.txt');

        $this->assertSame(2, EvidenceRecord::query()->where('evidence_type', 'nessus-patch')->count());
    }

    #[Test]
    public function a_dry_run_does_not_write_or_move(): void
    {
        $this->copyFixture('patch-scan.nessus');

        $this->artisan('opengrc:nessus:ingest:dir', array_merge($this->commandOptions(), ['--dry-run' => true]))
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'patch-scan.nessus');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_malformed_file_is_moved_to_failed_with_an_error_sidecar(): void
    {
        file_put_contents($this->incoming.DIRECTORY_SEPARATOR.'bad.nessus', '{');

        $this->artisan('opengrc:nessus:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('bad.nessus')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->incoming.DIRECTORY_SEPARATOR.'bad.nessus');
        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'bad.nessus');
        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'bad.nessus.error.txt');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function an_oversized_file_is_rejected_without_being_parsed(): void
    {
        config()->set('patch.ingest.max_bytes', 8);
        $this->copyFixture('patch-scan.nessus');

        $this->artisan('opengrc:nessus:ingest:dir', $this->commandOptions())
            ->assertFailed();

        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'patch-scan.nessus');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_symlink_in_the_drop_folder_is_skipped(): void
    {
        $target = $this->base.DIRECTORY_SEPARATOR.'target.nessus';
        copy(base_path('tests/Fixtures/nessus/patch-scan.nessus'), $target);

        if (! @symlink($target, $this->incoming.DIRECTORY_SEPARATOR.'link.nessus')) {
            $this->markTestSkipped('This platform does not allow file symlinks for the test user.');
        }

        $this->artisan('opengrc:nessus:ingest:dir', $this->commandOptions())
            ->assertSuccessful();

        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'link.nessus');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_missing_incoming_directory_is_a_no_op(): void
    {
        File::deleteDirectory($this->incoming);

        $this->artisan('opengrc:nessus:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('nothing to do')
            ->assertSuccessful();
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
            base_path('tests/Fixtures/nessus/'.$name),
            $this->incoming.DIRECTORY_SEPARATOR.$name,
        );
    }
}
