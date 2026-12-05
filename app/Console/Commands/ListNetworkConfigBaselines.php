<?php

namespace App\Console\Commands;

use App\Models\NetworkConfigBaseline;
use Illuminate\Console\Command;

/**
 * List the approved configuration baselines.
 *
 * A baseline with no approver is still listed; the command does not pretend the
 * approval had a named person when the operator did not supply one.
 */
class ListNetworkConfigBaselines extends Command
{
    protected $signature = 'opengrc:network:baseline:list
                            {--json : Output machine-readable JSON}';

    protected $description = 'List approved network configuration baselines';

    public function handle(): int
    {
        $baselines = NetworkConfigBaseline::query()
            ->with(['asset', 'approvedBy'])
            ->orderBy('external_id')
            ->get();

        if ($baselines->isEmpty()) {
            $this->info('No network configuration baselines have been approved.');

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($baselines->map(fn (NetworkConfigBaseline $baseline): array => [
                'external_id' => $baseline->external_id,
                'asset' => $baseline->asset?->name,
                'config_hash' => $baseline->config_hash,
                'approved_at' => $baseline->approved_at?->toIso8601ZuluString(),
                'approved_by' => $baseline->approvedBy?->email,
                'note' => $baseline->note,
            ])->values()->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Device', 'Asset', 'Hash', 'Approved at', 'Approved by', 'Note'],
            $baselines->map(fn (NetworkConfigBaseline $baseline): array => [
                $baseline->external_id,
                $baseline->asset?->name ?? '-',
                substr($baseline->config_hash, 0, 16).'...',
                $baseline->approved_at?->toIso8601ZuluString() ?? '-',
                $baseline->approvedBy?->email ?? '-',
                $baseline->note ?? '-',
            ])->all()
        );

        return self::SUCCESS;
    }
}
