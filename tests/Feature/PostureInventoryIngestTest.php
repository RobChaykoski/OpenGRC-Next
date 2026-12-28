<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ModelArtifactStatus;
use App\Models\Application;
use App\Models\Asset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\ModelArtifact;
use App\Models\User;
use App\Services\Posture\PostureInventoryIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PostureInventoryIngestTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_a_discovered_application_and_a_proposed_model(): void
    {
        $report = app(PostureInventoryIngestor::class)->ingest($this->inventory());

        $asset = Asset::query()->where('hostname', 'web-01')->firstOrFail();
        $application = Application::query()->where('external_key', 'app:open-webui')->sole();
        $ollama = Application::query()->where('external_key', 'app:ollama')->sole();
        $model = ModelArtifact::query()->sole();

        $this->assertTrue($report['asset_created']);
        $this->assertSame(2, $report['applications_created']);
        $this->assertSame(1, $report['models_created']);

        $this->assertSame(ApplicationStatus::DISCOVERED, $application->status);
        $this->assertSame('app:open-webui', $application->external_key);
        $this->assertSame('posture', $application->source);
        $this->assertNull($application->owner_id);
        $this->assertTrue($application->assets()->whereKey($asset->getKey())->exists());

        $this->assertSame(ModelArtifactStatus::Proposed, $model->status);
        $this->assertSame('unverified', $model->provenance_status);
        $this->assertSame('gguf', $model->format?->value);
        $this->assertSame($asset->getKey(), $model->asset_id);
        $this->assertSame($ollama->getKey(), $model->application_id);

        $record = EvidenceRecord::query()->sole();

        $this->assertSame('posture-inventory', $record->evidence_type);
        $this->assertSame($asset->getKey(), $record->asset_id);
        $this->assertSame('opengrc.posture/v1', $record->payload['schema']);

        $this->assertFalse(EvidenceSource::query()->where('name', 'Posture inventory')->sole()->enabled);
    }

    #[Test]
    public function re_ingesting_updates_instead_of_duplicating(): void
    {
        $ingestor = app(PostureInventoryIngestor::class);
        $ingestor->ingest($this->inventory());

        $second = $ingestor->ingest($this->inventory([
            'capturedAt' => '2026-12-04T12:00:00Z',
        ]));

        $this->assertSame(0, $second['applications_created']);
        $this->assertSame(2, $second['applications_updated']);
        $this->assertSame(0, $second['models_created']);
        $this->assertSame(1, $second['models_updated']);
        $this->assertSame(2, Application::query()->count());
        $this->assertSame(1, ModelArtifact::query()->count());
        $this->assertSame(2, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_reviewed_application_is_not_overwritten(): void
    {
        $ingestor = app(PostureInventoryIngestor::class);
        $ingestor->ingest($this->inventory());

        $application = Application::query()->where('external_key', 'app:open-webui')->sole();
        $application->forceFill([
            'name' => 'Reviewed Open WebUI',
            'status' => ApplicationStatus::APPROVED,
            'owner_id' => User::factory()->create()->getKey(),
        ])->save();

        $ingestor->ingest($this->inventory([
            'capturedAt' => '2026-12-04T12:00:00Z',
            'applications' => [
                ['key' => 'app:open-webui', 'name' => 'Open WebUI', 'kind' => 'data-directory'],
            ],
        ]));

        $application->refresh();

        $this->assertSame('Reviewed Open WebUI', $application->name);
        $this->assertSame(ApplicationStatus::APPROVED, $application->status);
        $this->assertSame('2026-12-04 12:00:00', $application->last_seen_at?->toDateTimeString());
    }

    #[Test]
    public function a_generic_huggingface_cache_file_is_stored_with_its_repository_name(): void
    {
        app(PostureInventoryIngestor::class)->ingest($this->inventory([
            'aiModels' => [
                [
                    'key' => 'file:/root/.cache/huggingface/hub/models--sentence-transformers--all-MiniLM-L6-v2/blobs/abc',
                    'name' => 'model_O1.onnx',
                    'format' => 'onnx',
                    'sizeBytes' => 1000,
                ],
            ],
        ]));

        $this->assertSame(
            'sentence-transformers/all-MiniLM-L6-v2 · model_O1.onnx',
            ModelArtifact::query()->sole()->name,
        );
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $report = app(PostureInventoryIngestor::class)->ingest($this->inventory(), dryRun: true);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, Application::query()->count());
        $this->assertSame(0, ModelArtifact::query()->count());
        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function an_unknown_schema_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(PostureInventoryIngestor::class)->ingest([
            'schema' => 'something/else',
            'asset' => ['identifier' => 'web-01'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function inventory(array $overrides = []): array
    {
        return array_merge([
            'schema' => 'opengrc.posture/v1',
            'tool' => ['name' => 'opengrc-posture', 'version' => '0.1.0'],
            'capturedAt' => '2026-12-03T12:00:00Z',
            'asset' => ['identifier' => 'web-01', 'hostname' => 'web-01'],
            'host' => ['hostname' => 'web-01', 'os' => 'Debian GNU/Linux 13'],
            'applications' => [
                [
                    'key' => 'app:open-webui',
                    'name' => 'Open WebUI',
                    'kind' => 'data-directory',
                    'confidence' => 75,
                    'evidence' => ['path' => '/root/.open-webui'],
                ],
                [
                    'key' => 'app:ollama',
                    'name' => 'Ollama',
                    'kind' => 'listening-port',
                    'confidence' => 85,
                    'evidence' => ['port' => 11434],
                ],
            ],
            'aiModels' => [
                [
                    'key' => 'ollama:qwen2.5-coder:7b',
                    'name' => 'qwen2.5-coder:7b',
                    'runtime' => 'ollama',
                    'runtimeVersion' => '0.40.19',
                    'format' => 'gguf',
                    'digest' => 'sha256:abc123',
                    'sizeBytes' => 1000,
                    'modifiedAt' => '2026-12-01T00:00:00Z',
                ],
            ],
        ], $overrides);
    }
}
