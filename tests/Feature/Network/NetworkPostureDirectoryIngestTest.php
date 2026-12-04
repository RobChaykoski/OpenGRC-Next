<?php

namespace Tests\Feature\Network;

use App\Models\EvidenceRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NetworkPostureDirectoryIngestTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $incoming;

    private string $processed;

    private string $failed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = storage_path('framework/testing/network-posture-'.Str::uuid());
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
    public function it_ingests_a_document_and_moves_it_to_processed(): void
    {
        $this->write('edge.json', $this->document());

        $this->artisan('opengrc:network:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('Directory ingest complete')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->incoming.DIRECTORY_SEPARATOR.'edge.json');
        $this->assertFileExists($this->processed.DIRECTORY_SEPARATOR.'edge.json');
        $this->assertSame(2, EvidenceRecord::query()->where('evidence_type', 'network-posture')->count());
    }

    #[Test]
    public function a_dry_run_does_not_write_or_move(): void
    {
        $this->write('edge.json', $this->document());

        $this->artisan('opengrc:network:ingest:dir', array_merge($this->commandOptions(), ['--dry-run' => true]))
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'edge.json');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_malformed_document_is_moved_to_failed_with_an_error_sidecar(): void
    {
        file_put_contents($this->incoming.DIRECTORY_SEPARATOR.'bad.json', '{');

        $this->artisan('opengrc:network:ingest:dir', $this->commandOptions())
            ->expectsOutputToContain('bad.json')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->incoming.DIRECTORY_SEPARATOR.'bad.json');
        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'bad.json');
        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'bad.json.error.txt');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function an_oversized_document_is_rejected_without_being_parsed(): void
    {
        config()->set('network_posture.ingest.max_bytes', 8);
        $this->write('large.json', $this->document());

        $this->artisan('opengrc:network:ingest:dir', $this->commandOptions())
            ->assertFailed();

        $this->assertFileExists($this->failed.DIRECTORY_SEPARATOR.'large.json');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_symlink_in_the_drop_folder_is_skipped(): void
    {
        $target = $this->base.DIRECTORY_SEPARATOR.'target.json';
        file_put_contents($target, json_encode($this->document(), JSON_THROW_ON_ERROR));

        if (! @symlink($target, $this->incoming.DIRECTORY_SEPARATOR.'link.json')) {
            $this->markTestSkipped('This platform does not allow file symlinks for the test user.');
        }

        $this->artisan('opengrc:network:ingest:dir', $this->commandOptions())
            ->assertSuccessful();

        $this->assertFileExists($this->incoming.DIRECTORY_SEPARATOR.'link.json');
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_missing_incoming_directory_is_a_no_op(): void
    {
        File::deleteDirectory($this->incoming);

        $this->artisan('opengrc:network:ingest:dir', $this->commandOptions())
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

    /**
     * @param  array<string, mixed>  $document
     */
    private function write(string $name, array $document): void
    {
        file_put_contents(
            $this->incoming.DIRECTORY_SEPARATOR.$name,
            json_encode($document, JSON_THROW_ON_ERROR),
        );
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
