<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private string $pack = 'ransomware-posture';

    /**
     * @var array<int, array{op: string, path: string, value: mixed}>
     */
    private array $assertions = [
        ['op' => 'gt', 'path' => 'canary.filesConfigured', 'value' => 0],
        ['op' => 'eq', 'path' => 'canary.filesMissing', 'value' => 0],
        ['op' => 'eq', 'path' => 'canary.filesModified', 'value' => 0],
        ['op' => 'eq', 'path' => 'canary.fimRealtime', 'value' => true],
        ['op' => 'gte', 'path' => 'canary.endpointAgents', 'value' => 1],
        ['op' => 'gte', 'path' => 'sensors.activeCoveragePercent', 'value' => 80],
        ['op' => 'eq', 'path' => 'opnsense.agentActive', 'value' => true],
        ['op' => 'gte', 'path' => 'opnsense.agentsActive', 'value' => 1],
        ['op' => 'gt', 'path' => 'opnsense.filterlogEventsRecent', 'value' => 0],
        ['op' => 'eq', 'path' => 'backup.proxmoxAvailable', 'value' => true],
        ['op' => 'eq', 'path' => 'backup.lastStatusOk', 'value' => true],
        ['op' => 'eq', 'path' => 'backup.jobStatusOk', 'value' => true],
        ['op' => 'eq', 'path' => 'backup.stale', 'value' => false],
        ['op' => 'gte', 'path' => 'backup.coveragePercent', 'value' => 95],
        ['op' => 'gte', 'path' => 'backup.retentionDays', 'value' => 7],
        ['op' => 'eq', 'path' => 'backup.tamperProtected', 'value' => true],
        ['op' => 'eq', 'path' => 'backup.restoreVerified', 'value' => true],
        ['op' => 'lte', 'path' => 'backup.restoreVerifiedAgeHours', 'value' => 192],
        ['op' => 'gt', 'path' => 'backup.restoreChecksumsTotal', 'value' => 0],
        ['op' => 'eq', 'path' => 'backup.restoreChecksumsFailed', 'value' => 0],
        ['op' => 'eq', 'path' => 'backup.restoreGzipFailures', 'value' => 0],
        ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 2],
    ];

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        $now = now();

        foreach (DB::table('control_validation_rules')->get(['id', 'definition']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (! is_array($definition) || ($definition['pack'] ?? null) !== $this->pack) {
                continue;
            }

            $definition['assert'] = $this->assertions;

            DB::table('control_validation_rules')->where('id', $rule->id)->update([
                'definition' => json_encode($definition, JSON_UNESCAPED_SLASHES),
                'version' => 3,
                'enabled' => true,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('control_validation_rules')) {
            return;
        }

        $previous = [
            ['op' => 'gt', 'path' => 'canary.filesConfigured', 'value' => 0],
            ['op' => 'eq', 'path' => 'canary.filesMissing', 'value' => 0],
            ['op' => 'eq', 'path' => 'canary.filesModified', 'value' => 0],
            ['op' => 'eq', 'path' => 'canary.fimRealtime', 'value' => true],
            ['op' => 'gte', 'path' => 'canary.endpointAgents', 'value' => 1],
            ['op' => 'gte', 'path' => 'sensors.activeCoveragePercent', 'value' => 80],
            ['op' => 'eq', 'path' => 'opnsense.agentActive', 'value' => true],
            ['op' => 'gte', 'path' => 'opnsense.agentsActive', 'value' => 1],
            ['op' => 'gt', 'path' => 'opnsense.filterlogEventsRecent', 'value' => 0],
            ['op' => 'eq', 'path' => 'backup.proxmoxAvailable', 'value' => true],
            ['op' => 'eq', 'path' => 'backup.lastStatusOk', 'value' => true],
            ['op' => 'eq', 'path' => 'backup.jobStatusOk', 'value' => true],
            ['op' => 'eq', 'path' => 'backup.stale', 'value' => false],
            ['op' => 'gte', 'path' => 'backup.coveragePercent', 'value' => 95],
            ['op' => 'gte', 'path' => 'backup.retentionDays', 'value' => 7],
            ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 2],
        ];

        foreach (DB::table('control_validation_rules')->get(['id', 'definition']) as $rule) {
            $definition = json_decode((string) $rule->definition, true);

            if (! is_array($definition) || ($definition['pack'] ?? null) !== $this->pack) {
                continue;
            }

            $definition['assert'] = $previous;

            DB::table('control_validation_rules')->where('id', $rule->id)->update([
                'definition' => json_encode($definition, JSON_UNESCAPED_SLASHES),
                'version' => 2,
                'enabled' => true,
                'updated_at' => now(),
            ]);
        }
    }
};
