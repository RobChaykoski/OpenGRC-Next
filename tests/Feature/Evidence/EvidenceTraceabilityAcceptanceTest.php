<?php

namespace Tests\Feature\Evidence;

use App\Enums\AssessmentRunStatus;
use App\Enums\ControlResultEvidenceRole;
use App\Enums\ControlResultFreshness;
use App\Enums\ControlStatus;
use App\Enums\DecisionType;
use App\Enums\DocumentClassification;
use App\Enums\EvidenceIntegrityStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceProvenanceStatus;
use App\Enums\EvidenceRelationshipType;
use App\Enums\EvidenceSeverity;
use App\Enums\EvidenceSourceType;
use App\Enums\FindingStatus;
use App\Models\Asset;
use App\Models\Control;
use App\Models\ControlResultEvidence;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\Decision;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRelationship;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Services\Evidence\ControlValidator;
use App\Services\Evidence\EvidenceArtifactStore;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ADR 0072 first acceptance test: ingest an OPNsense configuration snapshot,
 * preserve and verify its bytes, associate it with a firewall asset, evaluate
 * one segmentation control, raise a finding, and keep the trail from the
 * finding back to the exact snapshot.
 */
class EvidenceTraceabilityAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_opnsense_snapshot_finding_traces_back_to_the_exact_artifact_and_rule_run(): void
    {
        Storage::fake('private');

        $firewall = Asset::create([
            'asset_tag' => 'FW-EDGE-01',
            'name' => 'FW-EDGE-01',
            'hostname' => 'fw-edge-01',
        ]);
        $control = Control::factory()->create(['code' => 'NET-SEG-001']);

        $source = EvidenceSource::create([
            'name' => 'OPNsense network posture',
            'type' => EvidenceSourceType::NetworkPosture,
            'enabled' => true,
        ]);
        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Completed,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'records_seen' => 1,
            'records_created' => 1,
        ]);

        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'firewall-config-snapshot'],
                'assert' => [
                    ['path' => 'interVlanRuleRestricted', 'op' => 'eq', 'value' => true],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);

        $candidate = new NormalisedEvidence(
            externalId: 'fw-edge-01:snapshot:2026-12-27T09:00:00Z',
            evidenceType: 'firewall-config-snapshot',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-12-27T09:03:00Z'),
            payload: [
                'firewall' => 'FW-EDGE-01',
                'interface' => 'opt2',
                'ruleId' => 'allow-vlan20-vlan30',
                'interVlanRuleRestricted' => false,
                'sourceZone' => 'VLAN20',
                'destinationZone' => 'VLAN30',
            ],
            assetIdentifier: $firewall->asset_tag,
            controlIdentifier: $control->code,
            observedAt: CarbonImmutable::parse('2026-12-27T10:00:00Z'),
            provenanceStatus: EvidenceProvenanceStatus::Imported,
            classification: DocumentClassification::Confidential,
        );

        $record = app(EvidenceIngestor::class)->ingest($source, $job, $candidate);
        $snapshotBytes = json_encode([
            'interface' => 'opt2',
            'rule' => 'allow-vlan20-vlan30',
            'source' => 'VLAN20',
            'destination' => 'VLAN30',
        ], JSON_THROW_ON_ERROR);

        $artifact = app(EvidenceArtifactStore::class)->store(
            $record,
            $snapshotBytes,
            'application/json',
            'FW-EDGE-01_config_snapshot_2026-12-27.json',
        );
        $artifact->verifyIntegrity();

        EvidenceRelationship::create([
            'from_type' => EvidenceRecord::class,
            'from_id' => $record->getKey(),
            'to_type' => Asset::class,
            'to_id' => $firewall->getKey(),
            'type' => EvidenceRelationshipType::ObservedOn,
            'confidence' => 'high',
            'rationale' => 'Snapshot captured from the firewall interface.',
        ]);

        $result = app(ControlValidator::class)->validateRule($rule);

        $validation = ControlValidation::query()->sole();
        $finding = Finding::query()->sole();
        $link = ControlResultEvidence::query()->sole();

        $this->assertSame(ControlStatus::Failed, $validation->status);
        $this->assertSame(ControlResultFreshness::Fresh, $validation->freshness_status);
        $this->assertSame(AssessmentRunStatus::Completed, $validation->assessmentRun?->execution_status);
        $this->assertSame($validation->assessmentRun?->getKey(), $result->assessment?->getKey());
        $this->assertSame(EvidenceRelationshipType::ObservedOn, $record->relationshipsFrom()->sole()->type);
        $this->assertSame(ControlResultEvidenceRole::Supports, $link->role);
        $this->assertSame($validation->getKey(), $link->control_validation_id);
        $this->assertSame($record->getKey(), $link->evidence_record_id);

        $this->assertSame(FindingStatus::Open, $finding->status);
        $this->assertSame($firewall->getKey(), $finding->asset_id);
        $this->assertSame($rule->getKey(), $finding->rule_id);
        $this->assertSame($control->getKey(), $finding->control_id);

        // The finding's validation link resolves to the immutable observation,
        // its artifact and the exact original bytes.
        $this->assertSame($record->getKey(), $validation->evidence_record_id);
        $this->assertSame($firewall->getKey(), $record->asset_id);
        $this->assertSame($control->getKey(), $record->control_id);
        $this->assertSame(EvidenceProvenanceStatus::Imported, $record->provenance_status);
        $this->assertSame(EvidenceIntegrityStatus::Verified, $artifact->integrity_status);
        $this->assertSame(hash('sha256', $snapshotBytes), $artifact->sha256);
        $this->assertSame($snapshotBytes, Storage::disk('private')->get($artifact->path));
        $this->assertSame(1, EvidenceArtifact::query()->count());

        $this->assertNotSame('', (string) $validation->assessmentRun?->input_manifest_hash);
        $this->assertSame($record->collected_at?->toDateTimeString(), $validation->assessmentRun?->evidence_cutoff_at?->toDateTimeString());
        $this->assertNotNull($validation->assessmentRun?->policy_bundle_version);

        // A governance disposition is separate: accepting the risk does not
        // rewrite the failed technical result or the immutable evidence.
        $decision = Decision::create([
            'decision_type' => DecisionType::RiskAccepted,
            'subject_type' => Finding::class,
            'subject_id' => $finding->getKey(),
            'decided_at' => now(),
            'rationale' => 'Accepted temporarily pending the VLAN segmentation migration.',
            'supporting_evidence_id' => $record->getKey(),
            'expires_at' => now()->addDays(30),
        ]);

        $finding->acceptRisk('Accepted pending segmentation migration.');

        $this->assertSame(FindingStatus::Accepted, $finding->fresh()?->status);
        $this->assertSame(ControlStatus::Failed, $validation->fresh()?->status);
        $this->assertSame($record->getKey(), $decision->supportingEvidence?->getKey());
        $this->assertSame(2, $finding->histories()->count());
    }
}
