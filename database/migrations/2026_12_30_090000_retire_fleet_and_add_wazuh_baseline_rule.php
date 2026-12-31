<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('controls') || ! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        $now = now();

        // Fleet is out of scope. Keep historical validation rows and the rule
        // record for auditability, but stop evaluating the retired evidence.
        foreach (DB::table('control_validation_rules')->get(['id', 'definition', 'enabled']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (! is_array($definition)) {
                continue;
            }

            if (($definition['pack'] ?? null) === 'fleet-posture'
                || ($definition['match']['evidence_type'] ?? null) === 'fleet-posture') {
                if ((bool) $rule->enabled) {
                    DB::table('control_validation_rules')->where('id', $rule->id)->update([
                        'enabled' => false,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        // Baseline configuration is evidenced from Wazuh SCA. PatchMon remains
        // the patch-compliance and patch-policy source on SI-2.
        $control = DB::table('controls')->where('code', 'CM-2')->orderBy('id')->first();

        if ($control === null) {
            return;
        }

        $exists = DB::table('control_validation_rules')
            ->where('control_id', $control->id)
            ->get(['definition'])
            ->contains(function (object $rule): bool {
                $definition = json_decode((string) $rule->definition, true);

                return is_array($definition) && ($definition['pack'] ?? null) === 'wazuh-sca-baseline';
            });

        if ($exists) {
            return;
        }

        DB::table('control_validation_rules')->insert([
            'control_id' => $control->id,
            'source_id' => null,
            'definition' => json_encode([
                'pack' => 'wazuh-sca-baseline',
                'match' => ['evidence_type' => 'sca-compliance'],
                'assert' => [
                    ['op' => 'eq', 'path' => 'agentActive', 'value' => true],
                    ['op' => 'eq', 'path' => 'invalid', 'value' => 0],
                    ['op' => 'eq', 'path' => 'fail', 'value' => 0],
                    ['op' => 'gt', 'path' => 'totalChecks', 'value' => 0],
                    ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 7],
                ],
            ], JSON_UNESCAPED_SLASHES),
            'severity' => 'high',
            'enabled' => true,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        DB::table('control_validation_rules')
            ->where('definition', 'like', '%wazuh-sca-baseline%')
            ->delete();

        foreach (DB::table('control_validation_rules')->get(['id', 'definition']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (is_array($definition)
                && (($definition['pack'] ?? null) === 'fleet-posture'
                    || ($definition['match']['evidence_type'] ?? null) === 'fleet-posture')) {
                DB::table('control_validation_rules')->where('id', $rule->id)->update(['enabled' => true]);
            }
        }
    }
};
