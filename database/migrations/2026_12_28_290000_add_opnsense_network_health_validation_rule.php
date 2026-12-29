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

        $control = DB::table('controls')->where('code', 'SI-4')->orderBy('id')->first();

        if ($control === null) {
            return;
        }

        $existing = DB::table('control_validation_rules')
            ->where('control_id', $control->id)
            ->get(['definition'])
            ->contains(function (object $rule): bool {
                $definition = json_decode((string) $rule->definition, true);

                return is_array($definition) && ($definition['pack'] ?? null) === 'opnsense-network-health';
            });

        if ($existing) {
            return;
        }

        $now = now();

        DB::table('control_validation_rules')->insert([
            'control_id' => $control->id,
            'source_id' => null,
            'definition' => json_encode([
                'pack' => 'opnsense-network-health',
                'match' => ['evidence_type' => 'opnsense-firmware'],
                'assert' => [
                    ['op' => 'eq', 'path' => 'system.ok', 'value' => true],
                    ['op' => 'lte', 'path' => 'resources.memory_used_percent', 'value' => 90],
                    ['op' => 'gt', 'path' => 'gateway_summary.total', 'value' => 0],
                    ['op' => 'eq', 'path' => 'gateway_summary.down', 'value' => 0],
                    ['op' => 'eq', 'path' => 'interface_statistics.error_total', 'value' => 0],
                    ['op' => 'gt', 'path' => 'routes.default_routes', 'value' => 0],
                    ['op' => 'eq', 'path' => 'arp.expired', 'value' => 0],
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
            ->where('definition', 'like', '%opnsense-network-health%')
            ->delete();
    }
};
