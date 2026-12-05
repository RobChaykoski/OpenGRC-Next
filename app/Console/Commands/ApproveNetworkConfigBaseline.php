<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Network\NetworkConfigBaselineService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Approve the configuration hash of the latest capture for one device.
 *
 * This records a human decision; it does not audit the configuration. A later
 * capture with a different hash is drift and fails NET-CFG-001.
 */
class ApproveNetworkConfigBaseline extends Command
{
    protected $signature = 'opengrc:network:baseline:approve
                            {device : Hostname or network:<hostname>}
                            {--note= : Why this configuration is approved}
                            {--user= : User id or email recorded as the approver}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Approve the latest captured configuration as the baseline for a network device';

    public function handle(NetworkConfigBaselineService $baselines): int
    {
        $approvedBy = null;

        if ($this->option('user') !== null) {
            $user = User::query()
                ->where('id', $this->option('user'))
                ->orWhere('email', $this->option('user'))
                ->first();

            if ($user === null) {
                $this->error('No user matches the --user value.');

                return self::FAILURE;
            }

            $approvedBy = $user->getKey();
        }

        try {
            $baseline = $baselines->approve(
                (string) $this->argument('device'),
                $approvedBy,
                $this->option('note') !== null ? (string) $this->option('note') : null,
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'external_id' => $baseline->external_id,
                'asset_id' => $baseline->asset_id,
                'config_hash' => $baseline->config_hash,
                'approved_at' => $baseline->approved_at?->toIso8601ZuluString(),
                'approved_by' => $baseline->approved_by,
                'note' => $baseline->note,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Field', 'Value'],
            [
                ['Device', $baseline->external_id],
                ['Hash', $baseline->config_hash],
                ['Approved at', $baseline->approved_at?->toIso8601ZuluString() ?? '-'],
                ['Approved by', $baseline->approved_by ?? '-'],
                ['Note', $baseline->note ?? '-'],
            ]
        );

        $this->info('Baseline approved. A later capture with a different hash is drift.');

        return self::SUCCESS;
    }
}
