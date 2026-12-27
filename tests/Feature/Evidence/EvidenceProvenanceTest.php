<?php

namespace Tests\Feature\Evidence;

use App\Contracts\EvidenceConnector;
use App\Enums\ControlStatus;
use App\Enums\DocumentClassification;
use App\Enums\EvidenceIntegrityStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceProvenanceStatus;
use App\Enums\EvidenceQualityStatus;
use App\Enums\EvidenceSourceHealth;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Evidence\CollectionRunner;
use App\Services\Evidence\ConnectorRegistry;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class EvidenceProvenanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProvenanceTestConnector::$evidence = [];
        ProvenanceTestConnector::$throw = null;

        app(ConnectorRegistry::class)->register(
            EvidenceSourceType::Patchmon,
            ProvenanceTestConnector::class
        );
    }

    #[Test]
    public function connector_evidence_defaults_to_direct_valid_and_verified(): void
    {
        [$source, $job] = $this->sourceAndJob();

        $record = app(EvidenceIngestor::class)->ingest($source, $job, $this->evidence('host-1'));

        $this->assertSame(EvidenceProvenanceStatus::Direct, $record->provenance_status);
        $this->assertSame(EvidenceQualityStatus::Valid, $record->quality_status);
        $this->assertSame(EvidenceIntegrityStatus::Verified, $record->integrity_status);
        $this->assertSame(DocumentClassification::Internal, $record->classification);
        $this->assertNull($record->observed_at);
    }

    #[Test]
    public function a_record_keeps_observed_time_provenance_quality_and_classification(): void
    {
        [$source, $job] = $this->sourceAndJob();

        $record = app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'imported-1',
            evidenceType: 'report-manifest',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-12-27T10:00:00Z'),
            payload: ['report_id' => 'R-1'],
            observedAt: CarbonImmutable::parse('2026-12-26T23:59:59Z'),
            provenanceStatus: EvidenceProvenanceStatus::Imported,
            qualityStatus: EvidenceQualityStatus::Incomplete,
            integrityStatus: EvidenceIntegrityStatus::Unverified,
            classification: DocumentClassification::Restricted,
        ));

        $this->assertSame(EvidenceProvenanceStatus::Imported, $record->provenance_status);
        $this->assertSame(EvidenceQualityStatus::Incomplete, $record->quality_status);
        $this->assertSame(EvidenceIntegrityStatus::Unverified, $record->integrity_status);
        $this->assertSame(DocumentClassification::Restricted, $record->classification);
        $this->assertSame('2026-12-26 23:59:59', $record->observed_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-27 10:00:00', $record->collected_at?->utc()->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_successful_collection_marks_the_source_healthy(): void
    {
        ProvenanceTestConnector::$evidence = [$this->evidence('host-1')];
        $source = $this->source();

        app(CollectionRunner::class)->run($source);
        $source->refresh();

        $this->assertSame(EvidenceSourceHealth::Healthy, $source->health_status);
        $this->assertNotNull($source->last_run_at);
        $this->assertNotNull($source->last_attempt_at);
        $this->assertNotNull($source->last_successful_at);
        $this->assertTrue($source->last_successful_at->equalTo($source->last_attempt_at));
    }

    #[Test]
    public function a_connector_failure_marks_the_source_unhealthy_without_losing_the_last_success(): void
    {
        $source = $this->source();

        $source->recordCollectionSuccess();
        $firstSuccess = $source->fresh()?->last_successful_at;
        $this->assertNotNull($firstSuccess);

        ProvenanceTestConnector::$throw = 'Vendor API unavailable';
        app(CollectionRunner::class)->run($source);
        $source->refresh();

        $this->assertSame(EvidenceSourceHealth::Unhealthy, $source->health_status);
        $this->assertNotNull($source->last_attempt_at);
        $this->assertTrue($source->last_successful_at?->equalTo($firstSuccess));
        $this->assertTrue($source->last_run_at?->equalTo($firstSuccess));
    }

    #[Test]
    public function a_partial_collection_is_degraded(): void
    {
        $source = $this->source();

        $source->recordCollectionSuccess(2);
        $source->refresh();

        $this->assertSame(EvidenceSourceHealth::Degraded, $source->health_status);
        $this->assertNotNull($source->last_successful_at);
    }

    #[Test]
    public function a_hash_verified_report_manifest_is_imported_with_verified_artifact_metadata(): void
    {
        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => base_path('tests/Fixtures/report/opnsense-firewall-audit-manifest.json'),
            '--sha256' => (string) hash_file('sha256', base_path('tests/Fixtures/report/opnsense-firewall-audit-manifest.json')),
            '--artifacts-dir' => base_path('tests/Fixtures/report'),
        ])->assertSuccessful();

        $record = EvidenceRecord::query()->sole();
        $source = EvidenceSource::query()->sole();

        $this->assertSame(EvidenceProvenanceStatus::Imported, $record->provenance_status);
        $this->assertSame(EvidenceQualityStatus::Valid, $record->quality_status);
        $this->assertSame(EvidenceIntegrityStatus::Verified, $record->integrity_status);
        $this->assertNotNull($record->observed_at);
        $this->assertSame(EvidenceSourceHealth::Healthy, $source->health_status);
        $this->assertNotNull($source->last_successful_at);

        $artifacts = EvidenceArtifact::query()->orderBy('id')->get();

        $this->assertCount(2, $artifacts);
        $this->assertSame('artifacts/report.html', $artifacts[0]->original_name);
        $this->assertSame('text/html', $artifacts[0]->media_type);
        $this->assertNull($artifacts[0]->path);
        $this->assertSame(EvidenceIntegrityStatus::Verified, $artifacts[0]->integrity_status);
        $this->assertSame(EvidenceArtifact::query()->count(), $record->artifacts()->count());
    }

    #[Test]
    public function an_unhashed_report_manifest_is_questionable_and_unverified(): void
    {
        $this->artisan('opengrc:evidence:report-manifest', [
            'path' => base_path('tests/Fixtures/report/opnsense-firewall-audit-manifest.json'),
            '--allow-unhashed' => true,
        ])->assertSuccessful();

        $record = EvidenceRecord::query()->sole();
        $artifacts = EvidenceArtifact::query()->get();

        $this->assertSame(EvidenceProvenanceStatus::Imported, $record->provenance_status);
        $this->assertSame(EvidenceQualityStatus::Questionable, $record->quality_status);
        $this->assertSame(EvidenceIntegrityStatus::Unverified, $record->integrity_status);
        $this->assertCount(2, $artifacts);
        $this->assertTrue($artifacts->every(
            fn (EvidenceArtifact $artifact): bool => $artifact->integrity_status === EvidenceIntegrityStatus::Unverified
        ));
    }

    /**
     * @return array{0: EvidenceSource, 1: EvidenceJob}
     */
    protected function sourceAndJob(): array
    {
        $source = $this->source();
        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        return [$source, $job];
    }

    protected function source(array $overrides = []): EvidenceSource
    {
        return EvidenceSource::create(array_merge([
            'name' => 'PatchMon provenance test',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://patchmon.test',
                'token' => 'secret-token',
            ],
        ], $overrides));
    }

    protected function evidence(string $externalId): NormalisedEvidence
    {
        return new NormalisedEvidence(
            externalId: $externalId,
            evidenceType: 'patch-compliance',
            status: ControlStatus::Failed,
            collectedAt: CarbonImmutable::parse('2026-12-27T09:00:00Z'),
            payload: ['securityUpdates' => 1],
        );
    }
}

final class ProvenanceTestConnector implements EvidenceConnector
{
    /** @var array<int, NormalisedEvidence> */
    public static array $evidence = [];

    public static ?string $throw = null;

    public function type(): EvidenceSourceType
    {
        return EvidenceSourceType::Patchmon;
    }

    public function collect(EvidenceSource $source): iterable
    {
        if (self::$throw !== null) {
            throw new RuntimeException(self::$throw);
        }

        return self::$evidence;
    }
}
