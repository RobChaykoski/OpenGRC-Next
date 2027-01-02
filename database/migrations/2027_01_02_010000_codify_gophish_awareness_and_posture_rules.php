<?php

use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Defaults codified from the awareness review. BRC may revise these values
     * through a new rule version; they are deliberately conservative and honest
     * about the current test-sized sample (it should fail until a real campaign
     * meets the sample size).
     */
    private const SAMPLE_SIZE = 10;

    private const CLICK_RATE_MAX = 10;

    private const SUBMITTED_RATE_MAX = 2;

    private const REPORTED_RATE_MIN = 20;

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('controls') || ! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        $at2 = DB::table('controls')->where('code', 'AT-2')->orderBy('id')->first();

        if ($at2 !== null) {
            $goPhishSource = $this->sourceId('GoPhish (production)');

            if ($goPhishSource !== null) {
                $this->replaceRule(
                    controlId: (int) $at2->id,
                    sourceId: $goPhishSource,
                    pack: 'gophish-awareness-v2',
                    match: ['evidence_type' => 'awareness-training'],
                    title: 'Completed GoPhish campaign with representative sample and baseline rates',
                    assertions: [
                        ['op' => 'eq', 'path' => 'aggregateOnly', 'value' => true],
                        ['op' => 'eq', 'path' => 'campaign.status', 'value' => 'Completed'],
                        ['op' => 'exists', 'path' => 'period.completedDate'],
                        ['op' => 'gte', 'path' => 'stats.sent', 'value' => self::SAMPLE_SIZE],
                        ['op' => 'lte', 'path' => 'rates.clickedPct', 'value' => self::CLICK_RATE_MAX],
                        ['op' => 'lte', 'path' => 'rates.submittedPct', 'value' => self::SUBMITTED_RATE_MAX],
                        ['op' => 'gte', 'path' => 'rates.reportedPct', 'value' => self::REPORTED_RATE_MIN],
                        ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 190],
                    ],
                );
            }

            // The Artex GoPhish posture verifier links its security-testing
            // evidence to AT-2 via controlIdentifier and the AppSec: artex source.
            $artexSource = $this->pushSourceId('AppSec: artex');

            if ($artexSource !== null) {
                $this->insertRuleIfMissing(
                    controlId: (int) $at2->id,
                    sourceId: $artexSource,
                    pack: 'gophish-posture',
                    match: ['schema' => 'artex.gophish-posture/v1'],
                    title: 'GoPhish SSO/API boundary verification passed',
                    assertions: [
                        ['op' => 'eq', 'path' => 'aggregateOnly', 'value' => true],
                        ['op' => 'eq', 'path' => 'schema', 'value' => 'artex.gophish-posture/v1'],
                        ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                        ['op' => 'eq', 'path' => 'summary.failed', 'value' => 0],
                        ['op' => 'eq', 'path' => 'summary.skipped', 'value' => 0],
                        ['op' => 'gte', 'path' => 'summary.passed', 'value' => 8],
                        ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 14],
                    ],
                );
            }
        }

        $at23 = DB::table('controls')->where('code', 'AT-2(3)')->orderBy('id')->first();

        if ($at23 !== null) {
            $vishingSource = $this->pushSourceId('External: infra');

            if ($vishingSource !== null) {
                $this->replaceRule(
                    controlId: (int) $at23->id,
                    sourceId: $vishingSource,
                    pack: 'vishing-awareness-v2',
                    match: ['evidence_type' => 'awareness-training'],
                    title: 'Authorized vishing/voicemail awareness campaign aggregate',
                    assertions: [
                        ['op' => 'eq', 'path' => 'aggregateOnly', 'value' => true],
                        ['op' => 'eq', 'path' => 'dryRun', 'value' => false],
                        ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                        ['op' => 'eq', 'path' => 'consent.verified', 'value' => true],
                        ['op' => 'gt', 'path' => 'delivery.callsAttempted', 'value' => 0],
                        ['op' => 'gt', 'path' => 'delivery.callsAccepted', 'value' => 0],
                        ['op' => 'eq', 'path' => 'controls.disclosureIncluded', 'value' => true],
                        ['op' => 'eq', 'path' => 'controls.callerIdOwned', 'value' => true],
                        ['op' => 'eq', 'path' => 'controls.noCredentialCapture', 'value' => true],
                        ['op' => 'eq', 'path' => 'controls.quietHoursEnforced', 'value' => true],
                        ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 190],
                    ],
                );
            }
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        $packs = ['gophish-awareness-v2', 'gophish-posture', 'vishing-awareness-v2'];

        foreach (DB::table('control_validation_rules')->get(['id', 'control_id', 'source_id', 'definition', 'version']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (! is_array($definition) || ! in_array($definition['pack'] ?? null, $packs, true)) {
                continue;
            }

            DB::table('control_validation_rules')->where('id', $rule->id)->delete();

            // Re-enable the prior version for the same control/source/evidence type.
            foreach (DB::table('control_validation_rules')
                ->where('control_id', $rule->control_id)
                ->where('source_id', $rule->source_id)
                ->where('version', '<', $rule->version)
                ->get(['id', 'definition']) as $previous) {
                $previousDefinition = json_decode((string) $previous->definition, true);

                if (is_array($previousDefinition)
                    && ($previousDefinition['match']['evidence_type'] ?? null) === 'awareness-training') {
                    DB::table('control_validation_rules')->where('id', $previous->id)->update(['enabled' => true]);
                }
            }
        }
    }

    /**
     * Replace older versions of the same rule pack while keeping history.
     *
     * @param  array<string, mixed>  $match
     * @param  array<int, array<string, mixed>>  $assertions
     */
    private function replaceRule(
        int $controlId,
        int $sourceId,
        string $pack,
        array $match,
        string $title,
        array $assertions,
    ): void {
        $existing = DB::table('control_validation_rules')
            ->where('control_id', $controlId)
            ->where('source_id', $sourceId)
            ->get(['id', 'definition', 'version']);

        $maxVersion = 0;
        $alreadyHasPack = false;

        foreach ($existing as $rule) {
            $definition = json_decode((string) $rule->definition, true);
            $maxVersion = max($maxVersion, (int) $rule->version);

            if (is_array($definition) && ($definition['pack'] ?? null) === $pack) {
                $alreadyHasPack = true;

                continue;
            }

            if (is_array($definition) && ($definition['match']['evidence_type'] ?? null) === 'awareness-training') {
                DB::table('control_validation_rules')->where('id', $rule->id)->update([
                    'enabled' => false,
                    'updated_at' => now(),
                ]);
            }
        }

        if ($alreadyHasPack) {
            return;
        }

        $now = now();

        DB::table('control_validation_rules')->insert([
            'control_id' => $controlId,
            'source_id' => $sourceId,
            'definition' => json_encode([
                'pack' => $pack,
                'match' => $match,
                'title' => $title,
                'assert' => $assertions,
            ], JSON_UNESCAPED_SLASHES),
            'severity' => 'high',
            'enabled' => true,
            'version' => $maxVersion + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $match
     * @param  array<int, array<string, mixed>>  $assertions
     */
    private function insertRuleIfMissing(
        int $controlId,
        int $sourceId,
        string $pack,
        array $match,
        string $title,
        array $assertions,
    ): void {
        $existing = DB::table('control_validation_rules')
            ->where('control_id', $controlId)
            ->where('source_id', $sourceId)
            ->get(['definition']);

        foreach ($existing as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (is_array($definition) && ($definition['pack'] ?? null) === $pack) {
                return;
            }
        }

        $maxVersion = (int) DB::table('control_validation_rules')
            ->where('control_id', $controlId)
            ->where('source_id', $sourceId)
            ->max('version');
        $now = now();

        DB::table('control_validation_rules')->insert([
            'control_id' => $controlId,
            'source_id' => $sourceId,
            'definition' => json_encode([
                'pack' => $pack,
                'match' => $match,
                'title' => $title,
                'assert' => $assertions,
            ], JSON_UNESCAPED_SLASHES),
            'severity' => 'high',
            'enabled' => true,
            'version' => $maxVersion + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function sourceId(string $name): ?int
    {
        $id = DB::table('evidence_sources')->where('name', $name)->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function pushSourceId(string $name): ?int
    {
        if (! DB::getSchemaBuilder()->hasTable('evidence_sources')) {
            return null;
        }

        $existing = $this->sourceId($name);

        if ($existing !== null) {
            return $existing;
        }

        $source = EvidenceSource::query()->firstOrCreate(
            ['name' => $name],
            [
                'type' => EvidenceSourceType::Other,
                'enabled' => false,
                'configuration' => [],
            ],
        );

        return (int) $source->getKey();
    }
};
