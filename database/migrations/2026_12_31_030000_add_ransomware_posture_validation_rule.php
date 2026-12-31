<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private string $pack = 'ransomware-posture';

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('controls') || ! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        $control = DB::table('controls')->where('code', 'SI-4')->orderBy('id')->first();

        if ($control === null) {
            return;
        }

        $exists = DB::table('control_validation_rules')
            ->where('control_id', $control->id)
            ->get(['definition'])
            ->contains(function (object $rule): bool {
                $definition = json_decode((string) $rule->definition, true);

                return is_array($definition) && ($definition['pack'] ?? null) === $this->pack;
            });

        if ($exists) {
            return;
        }

        $now = now();

        DB::table('control_validation_rules')->insert([
            'control_id' => $control->id,
            'source_id' => null,
            'definition' => json_encode([
                'pack' => $this->pack,
                'match' => ['evidence_type' => 'ransomware-posture'],
                'assert' => [
                    ['op' => 'gt', 'path' => 'canary.filesConfigured', 'value' => 0],
                    ['op' => 'eq', 'path' => 'canary.filesMissing', 'value' => 0],
                    ['op' => 'eq', 'path' => 'canary.filesModified', 'value' => 0],
                    ['op' => 'eq', 'path' => 'canary.fimRealtime', 'value' => true],
                    ['op' => 'gte', 'path' => 'sensors.activeCoveragePercent', 'value' => 80],
                    ['op' => 'eq', 'path' => 'opnsense.agentActive', 'value' => true],
                    ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 2],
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
            ->where('definition', 'like', '%"pack":"'.$this->pack.'"%')
            ->delete();
    }
};
