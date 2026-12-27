<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\DecisionType;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSeverity;
use App\Enums\EvidenceSourceType;
use App\Enums\FindingSource;
use App\Enums\FindingStatus;
use App\Models\Decision;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Models\User;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DecisionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_decision_records_actor_authority_scope_evidence_and_dates(): void
    {
        $actor = User::factory()->create();
        $finding = $this->finding();
        $record = $this->record();

        $decision = Decision::create([
            'decision_type' => DecisionType::RiskAccepted,
            'subject_type' => Finding::class,
            'subject_id' => $finding->getKey(),
            'actor_id' => $actor->getKey(),
            'authority' => 'CISO delegate',
            'decided_at' => now(),
            'rationale' => 'Accepted until the Q1 firewall replacement.',
            'scope' => ['finding_id' => $finding->getKey()],
            'supporting_evidence_id' => $record->getKey(),
            'expires_at' => now()->addMonth(),
            'review_at' => now()->addWeek(),
        ]);

        $this->assertSame(DecisionType::RiskAccepted, $decision->decision_type);
        $this->assertSame($finding->getKey(), $decision->subject?->getKey());
        $this->assertSame($actor->getKey(), $decision->actor?->getKey());
        $this->assertSame($record->getKey(), $decision->supportingEvidence?->getKey());
        $this->assertSame(['finding_id' => $finding->getKey()], $decision->scope);
        $this->assertTrue($decision->expires_at?->isFuture() ?? false);
        $this->assertTrue($decision->review_at?->isFuture() ?? false);

        $next = Decision::create([
            'decision_type' => DecisionType::RemediationApproved,
            'subject_type' => Finding::class,
            'subject_id' => $finding->getKey(),
            'actor_id' => $actor->getKey(),
            'authority' => 'Network owner',
            'decided_at' => now(),
            'rationale' => 'Replace the rule and retest.',
            'previous_decision_id' => $decision->getKey(),
        ]);

        $this->assertSame($decision->getKey(), $next->previousDecision?->getKey());
        $this->assertSame(1, $decision->nextDecisions()->count());
    }

    #[Test]
    public function a_decision_cannot_be_edited_or_deleted(): void
    {
        $decision = $this->decision();

        try {
            $decision->update(['rationale' => 'changed']);
            $this->fail('A decision update should be rejected.');
        } catch (LogicException) {
            // expected
        }

        $this->expectException(LogicException::class);

        $decision->delete();
    }

    protected function decision(): Decision
    {
        return Decision::create([
            'decision_type' => DecisionType::FindingAccepted,
            'decided_at' => now(),
            'rationale' => 'Temporary acceptance.',
        ]);
    }

    protected function finding(): Finding
    {
        return Finding::create([
            'title' => 'Overly permissive rule',
            'description' => 'The firewall permits unrestricted inter-VLAN traffic.',
            'severity' => EvidenceSeverity::High,
            'status' => FindingStatus::Open,
            'source' => FindingSource::Manual,
            'identified_at' => now(),
        ]);
    }

    protected function record(): EvidenceRecord
    {
        $source = EvidenceSource::create([
            'name' => 'Decision evidence source',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'host-1',
            evidenceType: 'patch-compliance',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-12-27T09:00:00Z'),
            payload: ['securityUpdates' => 0],
        ));
    }
}
