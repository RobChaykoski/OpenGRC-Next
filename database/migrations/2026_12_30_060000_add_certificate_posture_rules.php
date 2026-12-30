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
        $packs = [
            [
                'control_code' => 'SC-17',
                'pack' => 'certificate-posture',
                'definition' => [
                    'pack' => 'certificate-posture',
                    'match' => ['evidence_type' => 'certificate-posture'],
                    'assert' => [
                        ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                        ['op' => 'gte', 'path' => 'certificates.checkedHosts', 'value' => 6],
                        ['op' => 'eq', 'path' => 'certificates.validationFailures', 'value' => 0],
                        ['op' => 'eq', 'path' => 'certificates.expired', 'value' => 0],
                        ['op' => 'eq', 'path' => 'certificates.expiringWithin21Days', 'value' => 0],
                        ['op' => 'gte', 'path' => 'certificates.minDaysRemaining', 'value' => 14],
                        ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 1],
                    ],
                ],
            ],
            [
                'control_code' => 'SC-8',
                'pack' => 'certificate-posture-transport',
                'definition' => [
                    'pack' => 'certificate-posture-transport',
                    'match' => ['evidence_type' => 'certificate-posture'],
                    'assert' => [
                        ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                        ['op' => 'eq', 'path' => 'certificates.validationFailures', 'value' => 0],
                        ['op' => 'eq', 'path' => 'certificates.expired', 'value' => 0],
                        ['op' => 'gt', 'path' => 'certificates.prometheusTargets', 'value' => 0],
                        ['op' => 'eq', 'path' => 'certificates.prometheusExpired', 'value' => 0],
                        ['op' => 'gte', 'path' => 'certificates.prometheusMinDaysRemaining', 'value' => 14],
                        ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 1],
                    ],
                ],
            ],
        ];

        foreach ($packs as $item) {
            $control = DB::table('controls')->where('code', $item['control_code'])->orderBy('id')->first();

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
                'definition' => json_encode($item['definition'], JSON_UNESCAPED_SLASHES),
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

        DB::table('control_validation_rules')
            ->where(function ($query): void {
                $query->where('definition', 'like', '%certificate-posture%')
                    ->orWhere('definition', 'like', '%certificate-posture-transport%');
            })
            ->delete();
    }
};
