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

        $control = DB::table('controls')->where('code', 'CP-9(1)')->orderBy('id')->first();

        if ($control === null) {
            return;
        }

        $now = now();
        $hasV2 = false;

        foreach (DB::table('control_validation_rules')->where('control_id', $control->id)->get(['id', 'definition']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (! is_array($definition) || ($definition['match']['evidence_type'] ?? null) !== 'backup-verification') {
                continue;
            }

            if (($definition['pack'] ?? null) === 'backup-verification-v2') {
                $hasV2 = true;

                continue;
            }

            // Keep the original aggregate rule history intact and retire it in
            // favour of the per-device rule.
            DB::table('control_validation_rules')->where('id', $rule->id)->update([
                'enabled' => false,
                'updated_at' => $now,
            ]);
        }

        if ($hasV2) {
            return;
        }

        DB::table('control_validation_rules')->insert([
            'control_id' => $control->id,
            'source_id' => null,
            'definition' => json_encode([
                'pack' => 'backup-verification-v2',
                'match' => ['evidence_type' => 'backup-verification'],
                'assert' => [
                    ['op' => 'eq', 'path' => 'verdict', 'value' => 'passed'],
                    ['op' => 'eq', 'path' => 'restic.statusOk', 'value' => true],
                    ['op' => 'eq', 'path' => 'restic.resticCheckOk', 'value' => true],
                    ['op' => 'eq', 'path' => 'restic.checksumsFailed', 'value' => 0],
                    ['op' => 'eq', 'path' => 'restic.gzipFailures', 'value' => 0],
                    ['op' => 'lte', 'path' => 'restic.verifiedAgeHours', 'value' => 192],
                    ['op' => 'eq', 'path' => 'proxmox.missingCount', 'value' => 0],
                    ['op' => 'eq', 'path' => 'proxmox.jobStatusOk', 'value' => true],
                    ['op' => 'eq', 'path' => 'proxmox.lastStatusOk', 'value' => true],
                    ['op' => 'gt', 'path' => 'proxmox.devicesTotal', 'value' => 0],
                    ['op' => 'eq', 'path' => 'proxmox.devicesMissing', 'value' => 0],
                    ['op' => 'eq', 'path' => 'proxmox.devicesFailed', 'value' => 0],
                    ['op' => 'eq', 'path' => 'proxmox.devicesStale', 'value' => 0],
                    ['op' => 'eq', 'path' => 'proxmox.devicesNeverBackedUp', 'value' => 0],
                    ['op' => 'exists', 'path' => 'devices.0.vmid'],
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

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        DB::table('control_validation_rules')
            ->where('definition', 'like', '%backup-verification-v2%')
            ->delete();

        foreach (DB::table('control_validation_rules')->get(['id', 'definition', 'version']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (is_array($definition)
                && ($definition['match']['evidence_type'] ?? null) === 'backup-verification'
                && (int) $rule->version === 1) {
                DB::table('control_validation_rules')->where('id', $rule->id)->update(['enabled' => true]);
            }
        }
    }
};
