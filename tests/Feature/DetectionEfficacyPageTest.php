<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\DetectionEfficacy;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Standard;
use App\Models\User;
use App\Services\Detection\BehaviouralDetectionMetrics;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DetectionEfficacyPageTest extends TestCase
{
    use RefreshDatabase;

    private EvidenceSource $source;

    private EvidenceJob $job;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-31T21:40:00Z'));

        $this->source = EvidenceSource::create([
            'name' => 'Behaviour detection validation: wazuh',
            'type' => EvidenceSourceType::Other,
            'enabled' => false,
        ]);
        $this->job = EvidenceJob::create([
            'source_id' => $this->source->getKey(),
            'status' => EvidenceJobStatus::Completed,
        ]);
    }

    #[Test]
    public function an_empty_programme_shows_unknown_and_no_stale_numbers(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($viewer)
            ->get(DetectionEfficacy::getUrl())
            ->assertOk()
            ->assertSee(__('detection.title'))
            ->assertSee(__('detection.tests_table.empty_heading'))
            ->assertSee(__('detection.posture.no_posture_heading'))
            ->assertSee(__('detection.unknown'))
            ->assertDontSee('0.0%');
    }

    #[Test]
    public function it_renders_live_detection_metrics_tests_and_ransomware_posture(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->record('manual:test-a', '2026-12-31T20:00:00Z', $this->behaviourPayload('detected', [
            'expectedSources' => ['wazuh'],
            'observedSources' => ['wazuh'],
            'context' => ['identity' => true, 'asset' => true, 'process' => true, 'network' => true],
        ], [
            'decision' => 'true_positive',
            'decisionCorrect' => true,
            'reopened' => false,
        ], [
            'containmentAttempted' => true,
            'containmentResult' => 'effective',
            'containmentVerified' => true,
            'detectionToContainmentSeconds' => 12,
            'recurrenceAfterRemediation' => false,
        ], ['preserved' => true]));

        $this->record('manual:test-b', '2026-12-31T20:05:00Z', $this->behaviourPayload('missed', [
            'expectedSources' => ['wazuh', 'opnsense'],
            'observedSources' => ['wazuh'],
            'context' => ['identity' => false, 'asset' => true, 'process' => false, 'network' => false],
        ], [
            'decision' => 'false_positive',
            'decisionCorrect' => false,
            'reopened' => true,
        ], [
            'containmentAttempted' => false,
            'containmentResult' => 'not_attempted',
            'containmentVerified' => false,
        ], ['preserved' => false]));

        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5', 'name' => 'NIST SP 800-53 Rev. 5']);
        $control = Control::factory()->create([
            'standard_id' => $standard->getKey(),
            'code' => 'SI-4',
            'title' => 'System Monitoring',
        ]);

        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'definition' => [
                'pack' => 'ransomware-posture',
                'match' => ['evidence_type' => 'ransomware-posture'],
                'assert' => [
                    ['op' => 'gt', 'path' => 'canary.filesConfigured', 'value' => 0],
                    ['op' => 'eq', 'path' => 'canary.filesMissing', 'value' => 0],
                ],
            ],
            'severity' => 'high',
            'enabled' => true,
            'version' => 2,
        ]);

        EvidenceRecord::create([
            'source_id' => $this->source->getKey(),
            'job_id' => $this->job->getKey(),
            'external_id' => 'ransomware-posture:wazuh',
            'evidence_type' => 'ransomware-posture',
            'status' => ControlStatus::Unknown,
            'control_id' => $control->getKey(),
            'collected_at' => CarbonImmutable::parse('2026-12-31T21:36:00Z'),
            'payload' => [
                'schema' => 'opengrc.ransomware-posture/v1',
                'canary' => [
                    'filesConfigured' => 3,
                    'filesIntact' => 3,
                    'filesMissing' => 0,
                    'filesModified' => 0,
                    'fimRealtime' => true,
                    'endpointAgents' => 1,
                    'lastTriggeredAt' => '2026-12-31T21:32:45.392+0000',
                ],
                'sensors' => ['agentsTotal' => 12, 'agentsActive' => 12, 'activeCoveragePercent' => 100.0],
                'opnsense' => ['agentActive' => true, 'agentsActive' => 2, 'filterlogEventsRecent' => 24],
                'backup' => [
                    'proxmoxAvailable' => true,
                    'lastStatusOk' => true,
                    'jobStatusOk' => true,
                    'stale' => false,
                    'coveragePercent' => 100.0,
                    'retentionDays' => 14,
                    'lastBackupAgeHours' => 1.3,
                    'tamperProtected' => null,
                    'restoreVerified' => true,
                    'restoreVerifiedAgeHours' => 0.9,
                ],
                'capturedAt' => '2026-12-31T21:36:00Z',
            ],
            'payload_sha256' => hash('sha256', 'ransomware-posture'),
            'idempotency_key' => hash('sha256', 'ransomware-posture-key'),
            'ingested_at' => CarbonImmutable::parse('2026-12-31T21:36:05Z'),
        ]);

        ControlValidation::create([
            'control_id' => $control->getKey(),
            'source_id' => $this->source->getKey(),
            'rule_id' => $rule->getKey(),
            'rule_version' => 2,
            'status' => ControlStatus::Effective,
            'result' => [
                'checks' => [
                    ['path' => 'canary.filesConfigured', 'result' => 'passed'],
                    ['path' => 'canary.filesMissing', 'result' => 'passed'],
                ],
            ],
            'evaluated_at' => CarbonImmutable::parse('2026-12-31T21:37:00Z'),
        ]);

        $response = $this->actingAs($viewer)->get(DetectionEfficacy::getUrl());

        $response->assertOk()
            ->assertSee(__('detection.title'))
            ->assertSee('manual:test-a')
            ->assertSee('manual:test-b')
            ->assertSee('T1059.001')
            ->assertSee('T1490')
            ->assertSee('50%')
            ->assertSee('62.5%')
            ->assertSee('SI-4')
            ->assertSee(__('detection.posture.validation'))
            ->assertSee('Effective')
            ->assertSee('3 of 3 intact')
            ->assertSee('1.3')
            ->assertSee(__('detection.posture.backup_restore_age', ['hours' => '0.9']))
            ->assertSee(__('detection.not_measured'))
            ->assertSee(__('detection.bdi.note'));

        $this->actingAs($viewer)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(__('detection.dashboard.title'))
            ->assertSee(__('detection.dashboard.open'))
            ->assertSee('62.5%');
    }

    /**
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, mixed>  $investigation
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    private function behaviourPayload(
        string $result,
        array $telemetry,
        array $investigation,
        array $response,
        array $evidence,
    ): array {
        return [
            'schema' => BehaviouralDetectionMetrics::SCHEMA,
            'test' => [
                'id' => 'test',
                'source' => 'manual',
                'behaviourId' => $result === 'missed' ? 'T1490' : 'T1059.001',
                'framework' => 'MITRE ATT&CK',
                'controlled' => true,
                'synthetic' => true,
                'executedAt' => '2026-12-31T20:00:00Z',
            ],
            'telemetry' => $telemetry,
            'detection' => ['result' => $result, 'latencySeconds' => 1.7, 'ruleIds' => ['wazuh:110421']],
            'investigation' => $investigation,
            'response' => $response,
            'evidence' => $evidence,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(string $externalId, string $capturedAt, array $payload): EvidenceRecord
    {
        return app(EvidenceIngestor::class)->ingest($this->source, $this->job, new NormalisedEvidence(
            externalId: $externalId,
            evidenceType: BehaviouralDetectionMetrics::EVIDENCE_TYPE,
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse($capturedAt),
            payload: $payload,
        ));
    }
}
