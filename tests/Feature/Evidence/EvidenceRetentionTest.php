<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\DeletionJobStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRetentionPolicy;
use App\Models\EvidenceSource;
use App\Models\LegalHold;
use App\Services\Evidence\EvidenceArtifactStore;
use App\Services\Evidence\EvidenceIngestor;
use App\Services\Evidence\EvidenceRetentionService;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvidenceRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
    }

    #[Test]
    public function a_dry_run_reports_candidates_without_disposing_the_file(): void
    {
        [$policy, $record, $artifact] = $this->expiredRecordWithArtifact();

        $job = app(EvidenceRetentionService::class)->run($policy->getKey(), dryRun: true);

        $this->assertTrue($job->dry_run);
        $this->assertSame(DeletionJobStatus::Completed, $job->status);
        $this->assertSame(1, $job->items_checked);
        $this->assertSame(0, $job->items_deleted);
        $this->assertTrue(Storage::disk('private')->exists($artifact->path));
        $this->assertNull($artifact->fresh()?->disposed_at);
        $this->assertSame('would_dispose', $job->details[0]['action']);
    }

    #[Test]
    public function an_expired_artifact_file_is_disposed_but_the_immutable_record_remains(): void
    {
        [$policy, $record, $artifact] = $this->expiredRecordWithArtifact();

        $job = app(EvidenceRetentionService::class)->run($policy->getKey(), dryRun: false);

        $this->assertSame(DeletionJobStatus::Completed, $job->status);
        $this->assertSame(1, $job->items_checked);
        $this->assertSame(1, $job->items_deleted);
        $this->assertFalse(Storage::disk('private')->exists($artifact->path));

        $artifact->refresh();

        $this->assertTrue($artifact->isDisposed());
        $this->assertSame('delete', $artifact->disposal_method);
        $this->assertNotNull(EvidenceRecord::query()->find($record->getKey()));
        $this->assertSame(hash('sha256', 'artifact bytes'), $artifact->sha256);
    }

    #[Test]
    public function an_active_legal_hold_prevents_disposal_until_released(): void
    {
        [$policy, $record, $artifact] = $this->expiredRecordWithArtifact();

        $hold = LegalHold::create([
            'evidence_record_id' => $record->getKey(),
            'reason' => 'Litigation hold',
            'authority' => 'Legal counsel',
        ]);

        $blocked = app(EvidenceRetentionService::class)->run($policy->getKey(), dryRun: false);

        $this->assertSame(0, $blocked->items_deleted);
        $this->assertSame(1, $blocked->items_skipped);
        $this->assertSame('legal_hold', $blocked->details[0]['reason']);
        $this->assertTrue(Storage::disk('private')->exists($artifact->path));
        $this->assertTrue($record->hasActiveLegalHold());

        $hold->release(null, 'Matter closed');

        $applied = app(EvidenceRetentionService::class)->run($policy->getKey(), dryRun: false);

        $this->assertSame(1, $applied->items_deleted);
        $this->assertFalse(Storage::disk('private')->exists($artifact->path));
    }

    #[Test]
    public function an_artifact_level_hold_also_prevents_disposal(): void
    {
        [$policy, $record, $artifact] = $this->expiredRecordWithArtifact();

        LegalHold::create([
            'evidence_artifact_id' => $artifact->getKey(),
            'reason' => 'Evidence preservation order',
        ]);

        $job = app(EvidenceRetentionService::class)->run($policy->getKey(), dryRun: false);

        $this->assertSame(0, $job->items_deleted);
        $this->assertSame(1, $job->items_skipped);
        $this->assertTrue(Storage::disk('private')->exists($artifact->path));
    }

    #[Test]
    public function a_record_inside_its_retention_window_is_not_touched(): void
    {
        $policy = $this->policy();
        $record = $this->record($policy, CarbonImmutable::now()->subDays(5)->utc());
        $artifact = app(EvidenceArtifactStore::class)->store($record, 'fresh bytes', 'text/plain', 'fresh.txt');

        $job = app(EvidenceRetentionService::class)->run($policy->getKey(), dryRun: false);

        $this->assertSame(0, $job->items_checked);
        $this->assertSame(0, $job->items_deleted);
        $this->assertTrue(Storage::disk('private')->exists($artifact->path));
    }

    #[Test]
    public function the_command_defaults_to_dry_run_and_only_applies_with_the_apply_flag(): void
    {
        [$policy, $record, $artifact] = $this->expiredRecordWithArtifact();
        $this->assertNotNull($record);

        $this->artisan('opengrc:evidence:retention', ['--policy' => $policy->getKey()])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('private')->exists($artifact->path));

        $this->artisan('opengrc:evidence:retention', [
            '--policy' => $policy->getKey(),
            '--apply' => true,
        ])
            ->expectsOutputToContain('Artifact files disposed')
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('private')->exists($artifact->path));
    }

    /**
     * @return array{0: EvidenceRetentionPolicy, 1: EvidenceRecord, 2: EvidenceArtifact}
     */
    protected function expiredRecordWithArtifact(): array
    {
        $policy = $this->policy();
        $record = $this->record($policy, CarbonImmutable::now()->subDays(60)->utc());
        $artifact = app(EvidenceArtifactStore::class)->store($record, 'artifact bytes', 'text/plain', 'old.txt');

        return [$policy, $record, $artifact];
    }

    protected function policy(): EvidenceRetentionPolicy
    {
        return EvidenceRetentionPolicy::create([
            'name' => 'Short retention',
            'retention_days' => 30,
            'start_event' => 'collected',
            'disposal_method' => 'delete',
            'is_active' => true,
        ]);
    }

    protected function record(EvidenceRetentionPolicy $policy, CarbonImmutable $collectedAt): EvidenceRecord
    {
        $source = EvidenceSource::create([
            'name' => 'Retention source '.$collectedAt->timestamp,
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'retention-host-'.$collectedAt->timestamp,
            evidenceType: 'patch-compliance',
            status: ControlStatus::Unknown,
            collectedAt: $collectedAt,
            payload: ['securityUpdates' => 0],
            retentionPolicyId: $policy->getKey(),
        ));
    }
}
