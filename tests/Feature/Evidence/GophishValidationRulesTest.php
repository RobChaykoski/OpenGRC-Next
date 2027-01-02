<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\Control;
use App\Models\EvidenceSource;
use App\Services\Evidence\ValidationRuleEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GophishValidationRulesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_migration_codifies_gophish_and_posture_rules_with_expected_thresholds(): void
    {
        $at2 = Control::factory()->create(['code' => 'AT-2']);
        $at23 = Control::factory()->create(['code' => 'AT-2(3)']);

        $gophishSource = EvidenceSource::create([
            'name' => 'GoPhish (production)',
            'type' => EvidenceSourceType::Gophish,
            'enabled' => true,
            'configuration' => [],
        ]);
        $externalSource = EvidenceSource::create([
            'name' => 'External: infra',
            'type' => EvidenceSourceType::Other,
            'enabled' => false,
            'configuration' => [],
        ]);
        EvidenceSource::create([
            'name' => 'AppSec: artex',
            'type' => EvidenceSourceType::Other,
            'enabled' => false,
            'configuration' => [],
        ]);

        foreach ([
            [$at2->id, $gophishSource->id, '{"match":{"evidence_type":"awareness-training"},"title":"Completed or active GoPhish campaign summary","assert":[]}'],
            [$at23->id, $externalSource->id, '{"match":{"evidence_type":"awareness-training"},"title":"Vishing","assert":[]}'],
        ] as [$controlId, $sourceId, $definition]) {
            DB::table('control_validation_rules')->insert([
                'control_id' => $controlId,
                'source_id' => $sourceId,
                'definition' => $definition,
                'severity' => 'high',
                'enabled' => true,
                'version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $migration = require database_path('migrations/2027_01_02_010000_codify_gophish_awareness_and_posture_rules.php');
        $migration->up();

        $this->assertSame(0, DB::table('control_validation_rules')
            ->where('control_id', $at2->id)
            ->where('source_id', $gophishSource->id)
            ->where('version', 1)
            ->value('enabled'));
        $this->assertSame(0, DB::table('control_validation_rules')
            ->where('control_id', $at23->id)
            ->where('source_id', $externalSource->id)
            ->where('version', 1)
            ->value('enabled'));

        $goPhish = $this->ruleFor($at2->id, 'gophish-awareness-v2');
        $vishing = $this->ruleFor($at23->id, 'vishing-awareness-v2');
        $posture = $this->ruleFor($at2->id, 'gophish-posture');

        $this->assertNotNull($goPhish);
        $this->assertNotNull($vishing);
        $this->assertNotNull($posture);
        $this->assertSame(2, $goPhish->version);
        $this->assertSame(2, $vishing->version);
        $this->assertSame(1, $posture->version);

        $evaluator = app(ValidationRuleEvaluator::class);
        $base = [
            'aggregateOnly' => true,
            'campaign' => ['status' => 'Completed'],
            'period' => ['completedDate' => '2026-10-09T16:00:00Z'],
            'stats' => ['sent' => 10],
            'rates' => ['clickedPct' => 5.0, 'submittedPct' => 1.0, 'reportedPct' => 25.0],
            'evidenceAgeDays' => 3,
        ];

        $this->assertSame(ControlStatus::Effective, $evaluator->evaluate($goPhish->definition, $base)['status']);
        $this->assertSame(ControlStatus::Failed, $evaluator->evaluate($goPhish->definition, array_merge($base, [
            'campaign' => ['status' => 'In progress'],
            'stats' => ['sent' => 1],
        ]))['status']);

        $vishingPayload = [
            'aggregateOnly' => true,
            'dryRun' => false,
            'verdict' => 'passed',
            'consent' => ['verified' => true],
            'delivery' => ['callsAttempted' => 2, 'callsAccepted' => 2],
            'controls' => [
                'disclosureIncluded' => true,
                'callerIdOwned' => true,
                'noCredentialCapture' => true,
                'quietHoursEnforced' => true,
            ],
            'evidenceAgeDays' => 3,
        ];
        $this->assertSame(ControlStatus::Effective, $evaluator->evaluate($vishing->definition, $vishingPayload)['status']);
        $this->assertSame(ControlStatus::Failed, $evaluator->evaluate($vishing->definition, array_merge($vishingPayload, [
            'verdict' => 'failed',
        ]))['status']);

        $posturePayload = [
            'schema' => 'artex.gophish-posture/v1',
            'verdict' => 'passed',
            'aggregateOnly' => true,
            'summary' => ['passed' => 8, 'failed' => 0, 'skipped' => 0],
            'evidenceAgeDays' => 2,
        ];
        $this->assertSame(ControlStatus::Effective, $evaluator->evaluate($posture->definition, $posturePayload)['status']);
        $this->assertSame(ControlStatus::Failed, $evaluator->evaluate($posture->definition, array_merge($posturePayload, [
            'summary' => ['passed' => 7, 'failed' => 1, 'skipped' => 0],
        ]))['status']);
    }

    private function ruleFor(int $controlId, string $pack): ?object
    {
        return DB::table('control_validation_rules')
            ->where('control_id', $controlId)
            ->get(['definition', 'version', 'enabled'])
            ->map(function (object $rule): object {
                $rule->definition = json_decode((string) $rule->definition, true);

                return $rule;
            })
            ->first(fn (object $rule): bool => is_array($rule->definition) && ($rule->definition['pack'] ?? null) === $pack);
    }
}
