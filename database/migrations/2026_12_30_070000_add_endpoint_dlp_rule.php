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

        $control = DB::table('controls')->where('code', 'SC-7')->orderBy('id')->first();

        if ($control === null) {
            return;
        }

        $exists = DB::table('control_validation_rules')
            ->where('control_id', $control->id)
            ->get(['definition'])
            ->contains(function (object $rule): bool {
                $definition = json_decode((string) $rule->definition, true);

                return is_array($definition) && ($definition['pack'] ?? null) === 'endpoint-dlp';
            });

        if ($exists) {
            return;
        }

        $now = now();

        DB::table('control_validation_rules')->insert([
            'control_id' => $control->id,
            'source_id' => null,
            'definition' => json_encode([
                'pack' => 'endpoint-dlp',
                'match' => ['evidence_type' => 'endpoint-dlp'],
                'assert' => [
                    ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                    ['op' => 'gt', 'path' => 'checks.total', 'value' => 0],
                    ['op' => 'gte', 'path' => 'checks.block', 'value' => 0],
                    ['op' => 'exists', 'path' => 'lastCheckAt'],
                    ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 1],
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
            ->where('definition', 'like', '%endpoint-dlp%')
            ->delete();
    }
};
