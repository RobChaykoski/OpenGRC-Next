<?php

namespace Tests\Feature\Api;

use App\Models\Control;
use App\Models\EvidenceRecord;
use App\Models\User;
use App\Services\Evidence\ValidationRuleEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvidenceIngestionApiTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_accepts_a_hash_verified_evidence_snapshot(): void
    {
        $token = $this->token();
        $evidence = $this->evidence();

        $this->withToken($token)
            ->postJson('/api/v1/evidence', [
                'id' => 'evidence-1',
                'sha256' => $this->digest($evidence),
                'scanId' => 'scan-1',
                'findingCount' => 1,
                'evidence' => $evidence,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'accepted');

        $this->assertSame(1, EvidenceRecord::query()->count());
        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'evidence-1',
            'evidence_type' => 'data-discovery',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Discovery: acme']);
    }

    #[Test]
    public function it_accepts_detection_coverage_evidence_and_links_a_control(): void
    {
        $control = Control::factory()->create(['code' => 'SI-4']);
        $evidence = $this->detectionEvidence();

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'detection-1',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'detection-coverage',
                'capturedAt' => '2026-11-20T10:00:00Z',
                'controlIdentifier' => 'SI-4',
                'evidence' => $evidence,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'accepted');

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'detection-1',
            'evidence_type' => 'detection-coverage',
            'control_id' => $control->getKey(),
            'asset_id' => null,
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Detection: acme']);
    }

    #[Test]
    public function it_accepts_ransomware_posture_evidence_and_evaluates_its_rule(): void
    {
        $control = Control::factory()->create(['code' => 'SI-4']);
        $evidence = [
            'schema' => 'opengrc.ransomware-posture/v1',
            'canary' => [
                'filesConfigured' => 3,
                'filesIntact' => 3,
                'filesMissing' => 0,
                'filesModified' => 0,
                'fimRealtime' => true,
                'endpointAgents' => 1,
                'lastTriggeredAt' => null,
            ],
            'sensors' => [
                'agentsTotal' => 12,
                'agentsActive' => 11,
                'agentsDisconnected' => 1,
                'activeCoveragePercent' => 91.7,
            ],
            'opnsense' => [
                'agentActive' => true,
                'lastSeenAt' => '2026-12-31T19:55:00Z',
                'agentsConfigured' => 2,
                'agentsActive' => 2,
                'filterlogEventsRecent' => 10,
                'filterlogLastEventAt' => '2026-12-31T19:59:00Z',
            ],
            'backup' => [
                'proxmoxAvailable' => true,
                'lastStatusOk' => true,
                'jobStatusOk' => true,
                'stale' => false,
                'coveragePercent' => 100.0,
                'covered' => 26,
                'total' => 26,
                'retentionDays' => 14,
                'lastBackupAgeHours' => 1.2,
                'tamperProtected' => null,
                'restoreVerified' => null,
            ],
            'capturedAt' => '2026-12-31T20:00:00Z',
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'ransomware-posture:wazuh',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'ransomware-posture',
                'capturedAt' => '2026-12-31T20:00:00Z',
                'controlIdentifier' => 'SI-4',
                'evidence' => $evidence,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'accepted');

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'ransomware-posture:wazuh',
            'evidence_type' => 'ransomware-posture',
            'control_id' => $control->getKey(),
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Ransomware posture: acme']);

        $definition = [
            'match' => ['evidence_type' => 'ransomware-posture'],
            'assert' => [
                ['op' => 'gt', 'path' => 'canary.filesConfigured', 'value' => 0],
                ['op' => 'eq', 'path' => 'canary.filesMissing', 'value' => 0],
                ['op' => 'eq', 'path' => 'canary.filesModified', 'value' => 0],
                ['op' => 'eq', 'path' => 'canary.fimRealtime', 'value' => true],
                ['op' => 'gte', 'path' => 'canary.endpointAgents', 'value' => 1],
                ['op' => 'gte', 'path' => 'sensors.activeCoveragePercent', 'value' => 80],
                ['op' => 'eq', 'path' => 'opnsense.agentActive', 'value' => true],
                ['op' => 'gte', 'path' => 'opnsense.agentsActive', 'value' => 1],
                ['op' => 'gt', 'path' => 'opnsense.filterlogEventsRecent', 'value' => 0],
                ['op' => 'eq', 'path' => 'backup.proxmoxAvailable', 'value' => true],
                ['op' => 'eq', 'path' => 'backup.lastStatusOk', 'value' => true],
                ['op' => 'eq', 'path' => 'backup.jobStatusOk', 'value' => true],
                ['op' => 'eq', 'path' => 'backup.stale', 'value' => false],
                ['op' => 'gte', 'path' => 'backup.coveragePercent', 'value' => 95],
                ['op' => 'gte', 'path' => 'backup.retentionDays', 'value' => 7],
                ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 2],
            ],
        ];

        $result = app(ValidationRuleEvaluator::class)->evaluate($definition, $evidence + ['evidenceAgeDays' => 0]);
        $this->assertSame('effective', $result['status']->value);

        $failed = app(ValidationRuleEvaluator::class)->evaluate($definition, array_replace_recursive($evidence, [
            'canary' => ['filesMissing' => 1],
        ]) + ['evidenceAgeDays' => 0]);
        $this->assertSame('failed', $failed['status']->value);
    }

    #[Test]
    public function it_accepts_endpoint_detection_posture_evidence(): void
    {
        $evidence = [
            'schema' => 'opengrc.endpoint-detection-posture/v1',
            'platform' => 'wazuh',
            'coverage' => ['assetsTotal' => 12, 'assetsWithSensor' => 12],
            'capturedAt' => '2026-12-31T20:00:00Z',
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'endpoint-detection-posture:wazuh',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'endpoint-detection-posture',
                'capturedAt' => '2026-12-31T20:00:00Z',
                'evidence' => $evidence,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('evidence_sources', ['name' => 'Endpoint detection posture: acme']);
    }

    #[Test]
    public function it_accepts_behaviour_detection_validation_evidence(): void
    {
        $evidence = [
            'schema' => 'opengrc.behaviour-detection-validation/v1',
            'test' => [
                'id' => 'atomic:T1059.001-1',
                'source' => 'atomic-red-team',
                'behaviourId' => 'T1059.001',
                'framework' => 'MITRE ATT&CK',
                'controlled' => true,
                'synthetic' => true,
                'executedAt' => '2026-12-31T20:00:00Z',
            ],
            'telemetry' => [
                'expectedSources' => ['wazuh', 'sysmon'],
                'observedSources' => ['wazuh', 'sysmon'],
                'context' => ['identity' => true, 'asset' => true, 'process' => true, 'network' => true],
            ],
            'detection' => ['result' => 'detected', 'latencySeconds' => 14],
            'investigation' => ['decision' => 'true_positive', 'decisionCorrect' => true, 'reopened' => false],
            'response' => [
                'containmentAttempted' => true,
                'containmentResult' => 'effective',
                'containmentVerified' => true,
                'detectionToContainmentSeconds' => 48,
                'recurrenceAfterRemediation' => false,
            ],
            'evidence' => ['preserved' => true],
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'atomic:T1059.001-1',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'behaviour-detection-validation',
                'capturedAt' => '2026-12-31T20:00:00Z',
                'evidence' => $evidence,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'atomic:T1059.001-1',
            'evidence_type' => 'behaviour-detection-validation',
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Behaviour detection validation: acme']);
    }

    #[Test]
    public function it_accepts_an_adversary_emulation_summary_from_the_range(): void
    {
        $control = Control::factory()->create(['code' => 'CA-8']);
        $evidence = $this->emulationEvidence();

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'emulation-1',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'adversary-emulation',
                'capturedAt' => '2026-11-20T10:00:00Z',
                'controlIdentifier' => 'CA-8',
                'evidence' => $evidence,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'emulation-1',
            'evidence_type' => 'adversary-emulation',
            'control_id' => $control->getKey(),
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Range: acme']);

        $record = EvidenceRecord::query()->where('external_id', 'emulation-1')->firstOrFail();

        $this->assertSame('atomic-red-team', $record->payload['library']);
        $this->assertSame(14, $record->payload['testsExecuted']);
        $this->assertSame(['T1059.001-1', 'T1053.005-2'], $record->payload['testIds']);
    }

    #[Test]
    public function it_accepts_a_wstg_security_testing_summary(): void
    {
        $control = Control::factory()->create(['code' => 'SA-11']);
        $evidence = $this->securityTestingEvidence();

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'security-testing-1',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'security-testing',
                'capturedAt' => '2026-11-20T10:00:00Z',
                'controlIdentifier' => 'SA-11',
                'evidence' => $evidence,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'security-testing-1',
            'evidence_type' => 'security-testing',
            'control_id' => $control->getKey(),
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'AppSec: acme']);

        $record = EvidenceRecord::query()->where('external_id', 'security-testing-1')->firstOrFail();

        $this->assertSame('owasp-wstg', $record->payload['methodology']);
        $this->assertSame('v42', $record->payload['methodologyVersion']);
        $this->assertSame(['WSTG-ATHN-01'], $record->payload['failedTestIds']);
    }

    #[Test]
    public function it_accepts_an_artex_patch_verification_summary(): void
    {
        $control = Control::factory()->create(['code' => 'SI-2']);
        $evidence = $this->patchVerificationEvidence();

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'artex-pv-task-42',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'patch-verification',
                'capturedAt' => '2026-12-28T22:00:00Z',
                'controlIdentifier' => 'SI-2',
                'evidence' => $evidence,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'accepted');

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'artex-pv-task-42',
            'evidence_type' => 'patch-verification',
            'control_id' => $control->getKey(),
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Patch verification: acme']);
    }

    #[Test]
    public function it_accepts_an_awareness_training_summary(): void
    {
        $evidence = [
            'schema' => 'opengrc.awareness-training/v1',
            'campaign' => [
                'id' => 7,
                'name' => 'Q4 finance awareness',
                'status' => 'Completed',
            ],
            'stats' => [
                'total' => 3,
                'sent' => 3,
                'opened' => 2,
                'clicked' => 0,
                'submittedData' => 0,
                'emailReported' => 1,
            ],
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'awareness-1',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'awareness-training',
                'capturedAt' => '2026-10-09T16:00:00Z',
                'evidence' => $evidence,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'awareness-1',
            'evidence_type' => 'awareness-training',
            'status' => 'unknown',
        ]);
    }

    #[Test]
    public function it_rejects_removed_fleet_posture_evidence(): void
    {
        $evidence = [
            'schema' => 'fleet-posture/v1',
            'generatedAt' => '2026-12-30T00:30:00Z',
            'verdict' => 'passed',
            'errors' => [],
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'fleet-posture-audit',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'fleet-posture',
                'capturedAt' => '2026-12-30T00:30:00Z',
                'evidence' => $evidence,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('evidenceType');

        $this->assertDatabaseMissing('evidence_records', [
            'external_id' => 'fleet-posture-audit',
        ]);
    }

    #[Test]
    public function it_accepts_certificate_posture_evidence(): void
    {
        $evidence = [
            'schema' => 'certificate-posture/v1',
            'generatedAt' => '2026-12-30T03:10:00Z',
            'verdict' => 'passed',
            'certificates' => [
                'checkedHosts' => 8,
                'validHosts' => 8,
                'validationFailures' => 0,
                'expired' => 0,
                'expiringWithin21Days' => 0,
                'minDaysRemaining' => 33,
                'prometheusTargets' => 29,
                'prometheusExpired' => 0,
                'prometheusExpiringWithin21Days' => 0,
                'prometheusMinDaysRemaining' => 52,
                'hosts' => [
                    ['host' => 'opengrc.swocts.com', 'port' => 443, 'daysRemaining' => 89, 'valid' => true],
                ],
            ],
            'errors' => [],
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'certificate-posture-audit',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'certificate-posture',
                'capturedAt' => '2026-12-30T03:10:00Z',
                'evidence' => $evidence,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'accepted');

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'certificate-posture-audit',
            'evidence_type' => 'certificate-posture',
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Certificate posture: acme']);
    }

    #[Test]
    public function it_accepts_endpoint_agent_evidence_types(): void
    {
        $token = $this->token();
        $cases = [
            'software-inventory' => [
                'id' => 'endpoint-inventory-test',
                'source' => 'Endpoint software inventory: acme',
                'evidence' => [
                    'schema' => 'opengrc.software-inventory/v1',
                    'generatedAt' => '2026-12-30T12:00:00Z',
                    'verdict' => 'passed',
                    'inventory' => ['collectionStatus' => 'ok', 'softwareCount' => 1, 'software' => [['name' => 'Example', 'version' => '1.0']]],
                    'errors' => [],
                ],
            ],
            'endpoint-compliance' => [
                'id' => 'endpoint-compliance-test',
                'source' => 'Endpoint compliance: acme',
                'evidence' => [
                    'schema' => 'opengrc.endpoint-compliance/v1',
                    'generatedAt' => '2026-12-30T12:00:00Z',
                    'policyVersion' => 'test-1',
                    'verdict' => 'passed',
                    'checks' => ['total' => 1, 'passed' => 1, 'failed' => 0, 'unknown' => 0, 'results' => []],
                    'errors' => [],
                ],
            ],
            'endpoint-patch-status' => [
                'id' => 'endpoint-patch-status-test',
                'source' => 'Endpoint patch status: acme',
                'evidence' => [
                    'schema' => 'opengrc.endpoint-patch-status/v1',
                    'generatedAt' => '2026-12-30T12:00:00Z',
                    'verdict' => 'passed',
                    'updates' => ['total' => 0, 'security' => 0, 'critical' => 0, 'rebootRequired' => false, 'pending' => []],
                    'errors' => [],
                ],
            ],
        ];

        foreach ($cases as $type => $case) {
            $this->withToken($token)
                ->postJson('/api/v1/evidence', [
                    'id' => $case['id'],
                    'sha256' => $this->digest($case['evidence']),
                    'evidenceType' => $type,
                    'capturedAt' => '2026-12-30T12:00:00Z',
                    'evidence' => $case['evidence'],
                ])
                ->assertCreated()
                ->assertJsonPath('status', 'accepted');

            $this->assertDatabaseHas('evidence_records', [
                'client_id' => 'acme',
                'external_id' => $case['id'],
                'evidence_type' => $type,
                'status' => 'unknown',
            ]);
            $this->assertDatabaseHas('evidence_sources', ['name' => $case['source']]);
        }
    }

    #[Test]
    public function it_accepts_endpoint_dlp_summary_evidence(): void
    {
        $evidence = [
            'schema' => 'endpoint-dlp/v1',
            'generatedAt' => '2026-12-30T03:20:00Z',
            'verdict' => 'passed',
            'checks' => [
                'total' => 12,
                'allow' => 8,
                'warn' => 2,
                'block' => 2,
                'matches' => 4,
            ],
            'lastCheckAt' => '2026-12-30T03:19:00Z',
            'errors' => [],
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'endpoint-dlp-audit',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'endpoint-dlp',
                'capturedAt' => '2026-12-30T03:20:00Z',
                'evidence' => $evidence,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'accepted');

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'endpoint-dlp-audit',
            'evidence_type' => 'endpoint-dlp',
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Endpoint DLP: acme']);
    }

    #[Test]
    public function it_rejects_an_unknown_evidence_type(): void
    {
        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'detection-2',
                'sha256' => str_repeat('a', 64),
                'evidenceType' => 'malware-sample',
                'evidence' => ['schema' => 'unknown'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('evidenceType');

        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function it_rejects_a_mismatched_hash(): void
    {
        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'evidence-2',
                'sha256' => str_repeat('a', 64),
                'evidence' => ['schema' => 'opendiscovery.evidence/v1'],
            ])
            ->assertStatus(422);

        $this->assertSame(0, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_replay_returns_the_original_record(): void
    {
        $token = $this->token();
        $evidence = $this->evidence();
        $body = [
            'id' => 'evidence-3',
            'sha256' => $this->digest($evidence),
            'evidence' => $evidence,
        ];

        $first = $this->withToken($token)->postJson('/api/v1/evidence', $body)->assertCreated();
        $second = $this->withToken($token)->postJson('/api/v1/evidence', $body)->assertOk();

        $this->assertSame(
            $first->json('evidenceId'),
            $second->json('evidenceId')
        );
        $this->assertSame(1, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_duplicate_external_id_does_not_create_a_second_row(): void
    {
        $token = $this->token();
        $first = $this->evidence();
        $second = ['schema' => 'opendiscovery.evidence/v1', 'scan' => ['id' => 'scan-other']];

        $this->withToken($token)->postJson('/api/v1/evidence', [
            'id' => 'evidence-4',
            'sha256' => $this->digest($first),
            'evidence' => $first,
        ])->assertCreated();

        $this->withToken($token)->postJson('/api/v1/evidence', [
            'id' => 'evidence-4',
            'sha256' => $this->digest($second),
            'evidence' => $second,
        ])->assertOk();

        $this->assertSame(1, EvidenceRecord::query()->count());
    }

    #[Test]
    public function a_new_snapshot_with_the_same_id_supersedes_the_previous_one(): void
    {
        $token = $this->token();
        $first = $this->evidence();
        $second = ['schema' => 'opendiscovery.evidence/v1', 'scan' => ['id' => 'scan-new']];

        $created = $this->withToken($token)->postJson('/api/v1/evidence', [
            'id' => 'service-snapshot',
            'sha256' => $this->digest($first),
            'capturedAt' => '2026-11-20T10:00:00Z',
            'evidence' => $first,
        ])->assertCreated();

        $new = $this->withToken($token)->postJson('/api/v1/evidence', [
            'id' => 'service-snapshot',
            'sha256' => $this->digest($second),
            'capturedAt' => '2026-11-21T10:00:00Z',
            'evidence' => $second,
        ])->assertCreated();

        $records = EvidenceRecord::query()
            ->where('external_id', 'service-snapshot')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $records);
        $this->assertSame($records[0]->getKey(), $records[1]->supersedes_id);
        $this->assertNotSame($created->json('evidenceId'), $new->json('evidenceId'));
    }

    #[Test]
    public function it_accepts_an_infrastructure_posture_snapshot(): void
    {
        $control = Control::factory()->create(['code' => 'CM-8']);
        $evidence = [
            'schema' => 'asset-inventory/v1',
            'generatedAt' => '2026-12-29T16:40:00Z',
            'verdict' => 'passed',
            'scanopy' => [
                'hostsTotal' => 50,
                'subnetsTotal' => 4,
                'daemonsUnreachable' => 0,
                'latestSeenAgeHours' => 16,
            ],
        ];

        $this->withToken($this->token())
            ->postJson('/api/v1/evidence', [
                'id' => 'asset-inventory-audit',
                'sha256' => $this->digest($evidence),
                'evidenceType' => 'asset-inventory',
                'capturedAt' => '2026-12-29T16:40:00Z',
                'controlIdentifier' => 'CM-8',
                'evidence' => $evidence,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'accepted');

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'acme',
            'external_id' => 'asset-inventory-audit',
            'evidence_type' => 'asset-inventory',
            'control_id' => $control->getKey(),
            'status' => 'unknown',
        ]);
        $this->assertDatabaseHas('evidence_sources', ['name' => 'Asset inventory: acme']);
    }

    #[Test]
    public function a_missing_token_returns_401_json(): void
    {
        $this->postJson('/api/v1/evidence', [])
            ->assertStatus(401)
            ->assertJsonStructure(['message']);
    }

    #[Test]
    public function a_token_without_the_scope_returns_403(): void
    {
        $this->withToken($this->token(abilities: []))
            ->postJson('/api/v1/evidence', [])
            ->assertStatus(403)
            ->assertJsonPath('message', 'The token is missing the evidence.write scope.');
    }

    #[Test]
    public function a_token_without_a_client_returns_403(): void
    {
        $this->withToken($this->token(clientId: null))
            ->postJson('/api/v1/evidence', [])
            ->assertStatus(403)
            ->assertJsonPath('message', 'The token is not bound to a client.');
    }

    /**
     * @param  array<int, string>  $abilities
     */
    private function token(array $abilities = ['evidence.write'], ?string $clientId = 'acme'): string
    {
        $new = User::factory()->create()->createToken('discovery', $abilities);

        if ($clientId !== null) {
            $new->accessToken->forceFill(['client_id' => $clientId])->save();
        }

        return $new->plainTextToken;
    }

    /**
     * @return array<string, mixed>
     */
    private function evidence(): array
    {
        return [
            'schema' => 'opendiscovery.evidence/v1',
            'scan' => ['id' => 'scan-1', 'findingsCount' => 1],
            'findings' => [['detector' => 'ca_sin', 'preview' => '04****86']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detectionEvidence(): array
    {
        return [
            'schema' => 'opengrc.detection-coverage/v1',
            'platform' => 'opendetectionengine',
            'sigmaRules' => 42,
            'yaraRules' => 18,
            'failingRules' => 1,
            'attackTechniquesCovered' => 37,
            'lastValidatedAgeDays' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emulationEvidence(): array
    {
        return [
            'schema' => 'opengrc.adversary-emulation/v1',
            'range' => 'ocr-lab-1',
            'operationId' => 'op-123',
            'adversary' => 'APT29',
            'planner' => 'atomic',
            'library' => 'atomic-red-team',
            'libraryVersion' => '2026.11',
            'techniquesAttempted' => 12,
            'techniquesSucceeded' => 5,
            'techniquesDetected' => 9,
            'techniquesPrevented' => 7,
            'undetectedTechniques' => 3,
            'unpreventedTechniques' => 5,
            'testsExecuted' => 14,
            'testsSucceeded' => 9,
            'testsFailed' => 5,
            'testIds' => ['T1059.001-1', 'T1053.005-2'],
            'detectionCoveragePercent' => 75.0,
            'preventionCoveragePercent' => 58.3,
            'assetIds' => ['asset-42'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function patchVerificationEvidence(): array
    {
        return [
            'schema' => 'artex.patch-verification/v1',
            'target' => ['name' => 'rccms-reporting', 'url' => 'http://172.16.16.88:8092'],
            'task' => ['id' => '42', 'status' => 'done', 'completed' => true],
            'findings' => [
                'total' => 0,
                'blocking' => 0,
                'critical' => 0,
                'high' => 0,
                'medium' => 0,
                'low' => 0,
            ],
            'verdict' => 'passed',
            'verifiedAt' => '2026-12-28T22:00:00Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function securityTestingEvidence(): array
    {
        return [
            'schema' => 'opengrc.security-testing/v1',
            'methodology' => 'owasp-wstg',
            'methodologyVersion' => 'v42',
            'applicationId' => 'app-42',
            'environment' => 'staging',
            'testsPlanned' => 90,
            'testsExecuted' => 88,
            'testsPassed' => 80,
            'testsFailed' => 8,
            'testsNotApplicable' => 2,
            'coveragePercent' => 97.8,
            'failedTestIds' => ['WSTG-ATHN-01'],
            'categories' => [
                'ATHN' => ['planned' => 10, 'executed' => 10, 'failed' => 1],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function digest(array $payload): string
    {
        $this->sort($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sort(array &$payload): void
    {
        ksort($payload);

        foreach ($payload as &$value) {
            if (is_array($value)) {
                $this->sort($value);
            }
        }
    }
}
