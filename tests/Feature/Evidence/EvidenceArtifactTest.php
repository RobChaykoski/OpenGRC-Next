<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\DocumentClassification;
use App\Enums\EvidenceArtifactQuarantineStatus;
use App\Enums\EvidenceIntegrityStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use App\Services\Evidence\EvidenceArtifactStore;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvidenceArtifactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
    }

    #[Test]
    public function it_preserves_the_original_bytes_and_hash_on_the_private_disk(): void
    {
        $record = $this->record();

        $artifact = app(EvidenceArtifactStore::class)->store(
            $record,
            '<opnsense><rule/></opnsense>',
            'application/xml',
            '..\\nested\\config.xml',
            DocumentClassification::Confidential,
        );

        $this->assertSame(hash('sha256', '<opnsense><rule/></opnsense>'), $artifact->sha256);
        $this->assertSame(strlen('<opnsense><rule/></opnsense>'), $artifact->byte_size);
        $this->assertSame('config.xml', $artifact->original_name);
        $this->assertSame('application/xml', $artifact->media_type);
        $this->assertSame('private', $artifact->disk);
        $this->assertSame(EvidenceIntegrityStatus::Verified, $artifact->integrity_status);
        $this->assertSame(DocumentClassification::Confidential, $artifact->classification);
        $this->assertSame($record->getKey(), $artifact->evidence_record_id);
        $this->assertSame('<opnsense><rule/></opnsense>', Storage::disk('private')->get($artifact->path));
        $this->assertArrayNotHasKey('path', $artifact->toArray());
        $this->assertTrue($artifact->verifyIntegrity());
    }

    #[Test]
    public function storing_the_same_bytes_for_the_same_record_is_idempotent(): void
    {
        $record = $this->record();
        $store = app(EvidenceArtifactStore::class);

        $first = $store->store($record, 'same bytes', 'text/plain', 'a.txt');
        $second = $store->store($record, 'same bytes', 'text/plain', 'b.txt');

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, EvidenceArtifact::query()->count());
        $this->assertSame('a.txt', $second->original_name);
    }

    #[Test]
    public function an_empty_artifact_is_rejected(): void
    {
        $record = $this->record();

        $this->expectException(\InvalidArgumentException::class);

        app(EvidenceArtifactStore::class)->store($record, '', 'text/plain');
    }

    #[Test]
    public function tampered_bytes_fail_integrity_verification(): void
    {
        $record = $this->record();

        $artifact = app(EvidenceArtifactStore::class)->store($record, 'original', 'text/plain', 'evidence.txt');
        Storage::disk('private')->put($artifact->path, 'tampered');

        $this->assertFalse($artifact->verifyIntegrity());
        $this->assertSame(EvidenceIntegrityStatus::Failed, $artifact->fresh()?->integrity_status);
    }

    #[Test]
    public function artifact_identity_is_immutable(): void
    {
        $artifact = app(EvidenceArtifactStore::class)->store($this->record(), 'original', 'text/plain');

        $this->expectException(LogicException::class);

        $artifact->update(['sha256' => str_repeat('a', 64)]);
    }

    #[Test]
    public function an_artifact_cannot_be_deleted(): void
    {
        $artifact = app(EvidenceArtifactStore::class)->store($this->record(), 'original', 'text/plain');

        $this->expectException(LogicException::class);

        $artifact->delete();
    }

    #[Test]
    public function operational_metadata_can_be_quarantined_without_rewriting_identity(): void
    {
        $artifact = app(EvidenceArtifactStore::class)->store($this->record(), 'original', 'text/plain');

        $artifact->markQuarantined();
        $artifact->refresh();

        $this->assertSame(EvidenceArtifactQuarantineStatus::Quarantined, $artifact->quarantine_status);
        $this->assertSame(hash('sha256', 'original'), $artifact->sha256);
    }

    #[Test]
    public function a_viewer_can_download_a_stored_artifact_through_private_storage(): void
    {
        $artifact = app(EvidenceArtifactStore::class)->store($this->record(), 'artifact content', 'text/plain', 'note.txt');
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($viewer)
            ->get('/app/priv-storage/'.$artifact->path)
            ->assertOk();
    }

    protected function record(): EvidenceRecord
    {
        $source = EvidenceSource::create([
            'name' => 'Artifact test source',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'artifact-1',
            evidenceType: 'config-snapshot',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-12-27T09:00:00Z'),
            payload: ['snapshot' => 'config'],
        ));
    }
}
