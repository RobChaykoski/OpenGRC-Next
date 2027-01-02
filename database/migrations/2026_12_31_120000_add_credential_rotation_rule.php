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

        $control = DB::table('controls')->where('code', 'IA-5')->orderBy('id')->first();

        if ($control === null) {
            return;
        }

        $exists = DB::table('control_validation_rules')
            ->where('control_id', $control->id)
            ->get(['definition'])
            ->contains(function (object $rule): bool {
                $definition = json_decode((string) $rule->definition, true);

                return is_array($definition) && ($definition['pack'] ?? null) === 'credential-rotation';
            });

        if ($exists) {
            return;
        }

        $now = now();
        DB::table('control_validation_rules')->insert([
            'control_id' => $control->id,
            'source_id' => null,
            'definition' => json_encode([
                'pack' => 'credential-rotation',
                'match' => ['evidence_type' => 'credential-rotation'],
                'assert' => [
                    ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                    ['op' => 'gte', 'path' => 'credentials.total', 'value' => 20],
                    ['op' => 'eq', 'path' => 'credentials.missingRotationPolicy', 'value' => 0],
                    ['op' => 'eq', 'path' => 'credentials.overdue', 'value' => 0],
                    ['op' => 'eq', 'path' => 'credentials.rotateNow', 'value' => 0],
                    ['op' => 'eq', 'path' => 'credentials.dueSoon', 'value' => 0],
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
            ->where('definition', 'like', '%credential-rotation%')
            ->delete();
    }
};
