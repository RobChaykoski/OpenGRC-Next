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

        $fleetControl = DB::table('controls')->where('code', 'CM-2')->orderBy('id')->first()
            ?? DB::table('controls')->where('code', 'CM-6')->orderBy('id')->first();

        if ($fleetControl !== null) {
            $exists = DB::table('control_validation_rules')
                ->where('control_id', $fleetControl->id)
                ->get(['definition'])
                ->contains(function (object $rule): bool {
                    $definition = json_decode((string) $rule->definition, true);

                    return is_array($definition) && ($definition['pack'] ?? null) === 'fleet-posture';
                });

            if (! $exists) {
                DB::table('control_validation_rules')->insert([
                    'control_id' => $fleetControl->id,
                    'source_id' => null,
                    'definition' => json_encode([
                        'pack' => 'fleet-posture',
                        'match' => ['evidence_type' => 'fleet-posture'],
                        'assert' => [
                            ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                            ['op' => 'exists', 'path' => 'fleet.version'],
                            ['op' => 'eq', 'path' => 'fleet.ssoEnabled', 'value' => true],
                            ['op' => 'gte', 'path' => 'fleet.hostsTotal', 'value' => 0],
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
        }

        $reportingControl = DB::table('controls')->where('code', 'CA-7')->orderBy('id')->first();

        if ($reportingControl !== null) {
            $hasV2 = false;

            foreach (DB::table('control_validation_rules')->where('control_id', $reportingControl->id)->get(['id', 'definition']) as $rule) {
                $definition = json_decode((string) $rule->definition, true);

                if (! is_array($definition) || ($definition['match']['evidence_type'] ?? null) !== 'reporting-assurance') {
                    continue;
                }

                if (($definition['pack'] ?? null) === 'reporting-assurance-v2') {
                    $hasV2 = true;

                    continue;
                }

                // The original rule required exactly six report kinds. Reporting
                // now publishes additional kinds, so retire the exact-count rule
                // and keep its history intact.
                DB::table('control_validation_rules')->where('id', $rule->id)->update([
                    'enabled' => false,
                    'updated_at' => $now,
                ]);
            }

            if (! $hasV2) {
                DB::table('control_validation_rules')->insert([
                    'control_id' => $reportingControl->id,
                    'source_id' => null,
                    'definition' => json_encode([
                        'pack' => 'reporting-assurance-v2',
                        'match' => ['evidence_type' => 'reporting-assurance'],
                        'assert' => [
                            ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                            ['op' => 'gte', 'path' => 'reporting.reportKindsTotal', 'value' => 6],
                            ['op' => 'gte', 'path' => 'reporting.reportKindsAvailable', 'value' => 6],
                            ['op' => 'eq', 'path' => 'reporting.reportKindsStale', 'value' => 0],
                            ['op' => 'eq', 'path' => 'reporting.scheduleEnabled', 'value' => true],
                            ['op' => 'eq', 'path' => 'reporting.scheduleLastRunFailed', 'value' => 0],
                            ['op' => 'lte', 'path' => 'reporting.latestReportAgeHours', 'value' => 48],
                            ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 1],
                        ],
                    ], JSON_UNESCAPED_SLASHES),
                    'severity' => 'high',
                    'enabled' => true,
                    'version' => 2,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        DB::table('control_validation_rules')
            ->where('definition', 'like', '%fleet-posture%')
            ->delete();

        DB::table('control_validation_rules')
            ->where('definition', 'like', '%reporting-assurance-v2%')
            ->delete();

        foreach (DB::table('control_validation_rules')->get(['id', 'definition', 'version']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (is_array($definition)
                && ($definition['match']['evidence_type'] ?? null) === 'reporting-assurance'
                && (int) $rule->version === 1) {
                DB::table('control_validation_rules')->where('id', $rule->id)->update(['enabled' => true]);
            }
        }
    }
};
