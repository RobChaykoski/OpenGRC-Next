<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceRelationshipType;
use App\Enums\EvidenceSourceType;
use App\Models\Asset;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRelationship;
use App\Models\EvidenceSource;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvidenceRelationshipTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_evidence_record_can_be_related_to_an_asset_with_a_type_and_validity(): void
    {
        $record = $this->record();
        $asset = Asset::create(['asset_tag' => 'AT-1', 'name' => 'edge-fw-01']);

        $relationship = EvidenceRelationship::create([
            'from_type' => EvidenceRecord::class,
            'from_id' => $record->getKey(),
            'to_type' => Asset::class,
            'to_id' => $asset->getKey(),
            'type' => EvidenceRelationshipType::ObservedOn,
            'valid_from' => now()->subDay(),
            'valid_to' => now()->addDay(),
            'confidence' => 'high',
            'rationale' => 'Configuration snapshot came from this firewall.',
        ]);

        $this->assertSame(EvidenceRelationshipType::ObservedOn, $relationship->type);
        $this->assertSame($record->getKey(), $relationship->from?->getKey());
        $this->assertSame($asset->getKey(), $relationship->to?->getKey());
        $this->assertSame(1, $record->relationshipsFrom()->count());
        $this->assertSame(1, EvidenceRelationship::query()->active()->count());
    }

    #[Test]
    public function expired_or_future_relationships_are_not_active(): void
    {
        $record = $this->record();
        $other = $this->record('second');

        EvidenceRelationship::create([
            'from_type' => EvidenceRecord::class,
            'from_id' => $record->getKey(),
            'to_type' => EvidenceRecord::class,
            'to_id' => $other->getKey(),
            'type' => EvidenceRelationshipType::Corroborates,
            'valid_from' => now()->subDays(10),
            'valid_to' => now()->subDay(),
        ]);

        EvidenceRelationship::create([
            'from_type' => EvidenceRecord::class,
            'from_id' => $record->getKey(),
            'to_type' => EvidenceRecord::class,
            'to_id' => $other->getKey(),
            'type' => EvidenceRelationshipType::RelatedTo,
            'valid_from' => now()->addDay(),
        ]);

        $this->assertSame(0, EvidenceRelationship::query()->active()->count());
    }

    #[Test]
    public function a_relationship_cannot_point_at_itself(): void
    {
        $record = $this->record();

        $this->expectException(InvalidArgumentException::class);

        EvidenceRelationship::create([
            'from_type' => EvidenceRecord::class,
            'from_id' => $record->getKey(),
            'to_type' => EvidenceRecord::class,
            'to_id' => $record->getKey(),
            'type' => EvidenceRelationshipType::RelatedTo,
        ]);
    }

    #[Test]
    public function a_relationship_cannot_end_before_it_starts(): void
    {
        $record = $this->record();
        $other = $this->record('second');

        $this->expectException(InvalidArgumentException::class);

        EvidenceRelationship::create([
            'from_type' => EvidenceRecord::class,
            'from_id' => $record->getKey(),
            'to_type' => EvidenceRecord::class,
            'to_id' => $other->getKey(),
            'type' => EvidenceRelationshipType::Supports,
            'valid_from' => now(),
            'valid_to' => now()->subDay(),
        ]);
    }

    protected function record(string $externalId = 'host-1'): EvidenceRecord
    {
        $source = EvidenceSource::create([
            'name' => 'Relationship source '.$externalId,
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: $externalId,
            evidenceType: 'patch-compliance',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-12-27T09:00:00Z'),
            payload: ['securityUpdates' => 0],
        ));
    }
}
