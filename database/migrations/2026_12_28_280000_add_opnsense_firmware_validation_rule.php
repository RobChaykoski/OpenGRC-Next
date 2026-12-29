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

        $control = DB::table('controls')->where('code', 'SI-2')->orderBy('id')->first();

        if ($control === null) {
            return;
        }

        $existing = DB::table('control_validation_rules')
            ->where('control_id', $control->id)
            ->get(['definition'])
            ->contains(function (object $rule): bool {
                $definition = json_decode((string) $rule->definition, true);

                return is_array($definition) && ($definition['pack'] ?? null) === 'opnsense-firmware';
            });

        if ($existing) {
            return;
        }

        $now = now();

        DB::table('control_validation_rules')->insert([
            'control_id' => $control->id,
            'source_id' => null,
            'definition' => json_encode([
                'pack' => 'opnsense-firmware',
                'match' => ['evidence_type' => 'opnsense-firmware'],
                'assert' => [
                    ['op' => 'eq', 'path' => 'upgrade_package_count', 'value' => 0],
                    ['op' => 'eq', 'path' => 'new_package_count', 'value' => 0],
                    ['op' => 'eq', 'path' => 'needs_reboot', 'value' => false],
                    ['op' => 'eq', 'path' => 'upgrade_needs_reboot', 'value' => false],
                    ['op' => 'eq', 'path' => 'connection', 'value' => 'ok'],
                    ['op' => 'eq', 'path' => 'repository', 'value' => 'ok'],
                    ['op' => 'eq', 'path' => 'system.ok', 'value' => true],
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
            ->where('definition', 'like', '%opnsense-firmware%')
            ->delete();
    }
};
