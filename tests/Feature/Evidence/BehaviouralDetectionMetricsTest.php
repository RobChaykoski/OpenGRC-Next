<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Detection\BehaviouralDetectionMetrics;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BehaviouralDetectionMetricsTest extends TestCase
{
    use RefreshDatabase;

    private EvidenceSource $source;

    private EvidenceJob $job;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = EvidenceSource::create([
            'name' => 'Behaviour detection validation: lab',
            'type' => EvidenceSourceType::Other,
            'enabled' => false,
        ]);
        $this->job = EvidenceJob::create([
            'source_id' => $this->source->getKey(),
            'status' => EvidenceJobStatus::Completed,
        ]);
    }

    #[Test]
    public function it_reports_detection_investigation_and_response_separately_from_latest_snapshots(): void
    {
        $this->record('atomic:test-a', '2026-12-31T19:00:00Z', $this->payload('missed'));
        $this->record('atomic:test-a', '2026-12-31T20:00:00Z', $this->payload('detected', [
            'expectedSources' => ['wazuh', 'sysmon'],
            'observedSources' => ['wazuh', 'sysmon'],
            'context' => ['identity' => true, 'asset' => true, 'process' => true, 'network' => true],
        ], [
            'decisionCorrect' => true,
            'reopened' => false,
        ], [
            'containmentAttempted' => true,
            'containmentResult' => 'effective',
            'containmentVerified' => true,
            'detectionToContainmentSeconds' => 30,
            'recurrenceAfterRemediation' => false,
        ], ['preserved' => true]));
        $this->record('atomic:test-b', '2026-12-31T20:00:00Z', $this->payload('partial', [
            'expectedSources' => ['wazuh'],
            'observedSources' => [],
            'context' => ['identity' => true, 'asset' => true, 'process' => false, 'network' => false],
        ], [
            'decisionCorrect' => true,
            'reopened' => false,
        ], [
            'containmentAttempted' => true,
            'containmentResult' => 'ineffective',
            'containmentVerified' => false,
            'recurrenceAfterRemediation' => false,
        ]));
        $this->record('atomic:test-c', '2026-12-31T20:00:00Z', $this->payload('missed', [
            'expectedSources' => ['wazuh'],
            'observedSources' => ['wazuh'],
            'context' => ['identity' => true, 'asset' => true, 'process' => true, 'network' => true],
        ], [
            'decisionCorrect' => false,
            'reopened' => true,
        ], [
            'containmentAttempted' => false,
            'recurrenceAfterRemediation' => false,
        ], ['preserved' => false]));
        $this->record('atomic:test-d', '2026-12-31T20:00:00Z', $this->payload('unknown', [
            'expectedSources' => ['opnsense'],
            'observedSources' => ['opnsense'],
        ]));

        $report = app(BehaviouralDetectionMetrics::class)->calculate();

        $this->assertSame(4, $report['scope']['latest_snapshots']);
        $this->assertSame(1, $report['detection']['detected']);
        $this->assertSame(1, $report['detection']['partial']);
        $this->assertSame(1, $report['detection']['missed']);
        $this->assertSame(1, $report['detection']['unknown']);
        $this->assertSame(33.3, $report['detection']['validated_behavioural_detection_coverage_percent']);
        $this->assertSame(33.3, $report['detection']['missed_detection_rate_percent']);
        $this->assertSame(75.0, $report['detection']['detection_validation_rate_percent']);

        $this->assertSame(3, $report['detection']['observability']['complete']);
        $this->assertSame(4, $report['detection']['observability']['assessed']);
        $this->assertSame(75.0, $report['detection']['observability']['score_percent']);

        $this->assertSame(2, $report['investigation']['decision_correct']);
        $this->assertSame(3, $report['investigation']['decision_assessed']);
        $this->assertSame(66.7, $report['investigation']['decision_accuracy_percent']);
        $this->assertSame(2, $report['investigation']['context_complete']);
        $this->assertSame(3, $report['investigation']['context_assessed']);
        $this->assertSame(66.7, $report['investigation']['context_completeness_percent']);
        $this->assertSame(['identity' => 3, 'asset' => 3, 'process' => 2, 'network' => 2], $report['investigation']['context_dimensions']);
        $this->assertSame(33.3, $report['investigation']['reopen_rate_percent']);
        $this->assertSame(50.0, $report['investigation']['evidence_preservation_rate_percent']);

        $this->assertSame(2, $report['response']['containment_attempts']);
        $this->assertSame(1, $report['response']['containment_verified']);
        $this->assertSame(1, $report['response']['effective_verified']);
        $this->assertSame(50.0, $report['response']['response_effectiveness_rate_percent']);
        $this->assertSame(50.0, $report['response']['containment_verification_rate_percent']);
        $this->assertSame(1, $report['response']['detection_to_containment_seconds']['sample']);
        $this->assertSame(30.0, $report['response']['detection_to_containment_seconds']['median']);
        $this->assertSame(30.0, $report['response']['detection_to_containment_seconds']['p90']);
        $this->assertSame(0.0, $report['response']['recurrence_after_remediation_rate_percent']);

        $this->assertSame(75.0, $report['behavioural_detection_integrity']['components']['observability']);
        $this->assertSame(33.3, $report['behavioural_detection_integrity']['components']['recognition']);
        $this->assertSame(66.7, $report['behavioural_detection_integrity']['components']['investigation']);
        $this->assertSame(50.0, $report['behavioural_detection_integrity']['components']['response']);
        $this->assertSame(56.3, $report['behavioural_detection_integrity']['composite_percent']);
        $this->assertFalse($report['behavioural_detection_integrity']['validated_industry_standard']);
    }

    #[Test]
    public function an_empty_programme_reports_unknown_not_zero_coverage(): void
    {
        $report = app(BehaviouralDetectionMetrics::class)->calculate();

        $this->assertSame(0, $report['scope']['latest_snapshots']);
        $this->assertNull($report['detection']['validated_behavioural_detection_coverage_percent']);
        $this->assertNull($report['detection']['missed_detection_rate_percent']);
        $this->assertNull($report['investigation']['decision_accuracy_percent']);
        $this->assertNull($report['response']['response_effectiveness_rate_percent']);
        $this->assertNull($report['behavioural_detection_integrity']['composite_percent']);
        $this->assertSame(['observability', 'recognition', 'investigation', 'response'], $report['behavioural_detection_integrity']['missing_components']);
    }

    #[Test]
    public function the_command_emits_the_scorecard_as_json(): void
    {
        $this->record('atomic:test-json', '2026-12-31T20:00:00Z', $this->payload('detected'));

        $this->artisan('opengrc:detection:metrics', ['--json' => true])
            ->expectsOutputToContain('"validated_behavioural_detection_coverage_percent": 100')
            ->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, mixed>  $investigation
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $evidence
     */
    private function payload(
        string $result,
        array $telemetry = [],
        array $investigation = [],
        array $response = [],
        array $evidence = [],
    ): array {
        return [
            'schema' => BehaviouralDetectionMetrics::SCHEMA,
            'test' => [
                'id' => 'test',
                'source' => 'atomic-red-team',
                'behaviourId' => 'T1059.001',
                'framework' => 'MITRE ATT&CK',
                'controlled' => true,
                'synthetic' => true,
                'executedAt' => '2026-12-31T20:00:00Z',
            ],
            'telemetry' => $telemetry,
            'detection' => ['result' => $result],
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
