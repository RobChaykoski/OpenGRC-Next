<?php

namespace App\Console\Commands;

use App\Enums\ExceptionStatus;
use App\Models\ExceptionRecord;
use Illuminate\Console\Command;

/**
 * Enforce exception expiry.
 *
 * An approved exception that has passed its expiration date is not silently
 * still valid. The status becomes Expired, which the register and the subject
 * view both show. Re-approval is a new decision, not a date roll-forward.
 */
class ExpireExceptions extends Command
{
    protected $signature = 'opengrc:exceptions:expire
                            {--dry-run : Report what would expire without changing status}';

    protected $description = 'Mark approved exceptions past their expiration date as expired';

    public function handle(): int
    {
        $query = ExceptionRecord::query()
            ->where('status', ExceptionStatus::Approved)
            ->whereNotNull('expiration_date')
            ->whereDate('expiration_date', '<', today());

        $count = (clone $query)->count();

        if ($count === 0) {
            $this->info('No exceptions to expire.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info("{$count} exception(s) would be marked expired.");

            return self::SUCCESS;
        }

        $updated = $query->update([
            'status' => ExceptionStatus::Expired,
            'updated_at' => now(),
        ]);

        $this->info("Marked {$updated} exception(s) as expired.");

        return self::SUCCESS;
    }
}
