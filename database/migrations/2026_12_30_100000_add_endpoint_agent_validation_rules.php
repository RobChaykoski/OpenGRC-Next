<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * @var array<int, array{control: string, pack: string, evidence_type: string, assert: array<int, array{op: string, path: string, value: mixed}>}>
     */
    private array $rules = [
        [
            'control' => 'CM-8',
            'pack' => 'endpoint-software-inventory',
            'evidence_type' => 'software-inventory',
            'assert' => [
                ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                ['op' => 'eq', 'path' => 'inventory.collectionStatus', 'value' => 'ok'],
                ['op' => 'gt', 'path' => 'inventory.softwareCount', 'value' => 0],
                ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 2],
            ],
        ],
        [
            'control' => 'CM-6',
            'pack' => 'endpoint-compliance',
            'evidence_type' => 'endpoint-compliance',
            'assert' => [
                ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                ['op' => 'gt', 'path' => 'checks.total', 'value' => 0],
                ['op' => 'eq', 'path' => 'checks.failed', 'value' => 0],
                ['op' => 'eq', 'path' => 'checks.unknown', 'value' => 0],
                ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 1],
            ],
        ],
        [
            'control' => 'SI-2',
            'pack' => 'endpoint-patch-status',
            'evidence_type' => 'endpoint-patch-status',
            'assert' => [
                ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                ['op' => 'eq', 'path' => 'updates.security', 'value' => 0],
                ['op' => 'eq', 'path' => 'updates.critical', 'value' => 0],
                ['op' => 'eq', 'path' => 'updates.rebootRequired', 'value' => false],
                ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 2],
            ],
        ],
    ];

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('controls') || ! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        $now = now();

        foreach ($this->rules as $item) {
            $control = DB::table('controls')->where('code', $item['control'])->orderBy('id')->first();

            if ($control === null) {
                continue;
            }

            $exists = DB::table('control_validation_rules')
                ->where('control_id', $control->id)
                ->get(['definition'])
                ->contains(function (object $rule) use ($item): bool {
                    $definition = json_decode((string) $rule->definition, true);

                    return is_array($definition) && ($definition['pack'] ?? null) === $item['pack'];
                });

            if ($exists) {
                continue;
            }

            DB::table('control_validation_rules')->insert([
                'control_id' => $control->id,
                'source_id' => null,
                'definition' => json_encode([
                    'pack' => $item['pack'],
                    'match' => ['evidence_type' => $item['evidence_type']],
                    'assert' => $item['assert'],
                ], JSON_UNESCAPED_SLASHES),
                'severity' => 'high',
                'enabled' => true,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        foreach ($this->rules as $item) {
            DB::table('control_validation_rules')
                ->where('definition', 'like', '%"pack":"'.$item['pack'].'"%')
                ->delete();
        }
    }
};
