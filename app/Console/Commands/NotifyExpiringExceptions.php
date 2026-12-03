<?php

namespace App\Console\Commands;

use App\Services\ExceptionExpiryReminder;
use Illuminate\Console\Command;

/**
 * Send the in-app reminder the exception register cannot.
 *
 * The register lists what is expiring for a person to read; this command puts
 * the same items in the requester's and approver's notification bell once per
 * exception and expiration date. It does not extend an exception.
 */
class NotifyExpiringExceptions extends Command
{
    protected $signature = 'opengrc:exceptions:notify
                            {--days= : Include exceptions expiring within this many days; defaults to config}
                            {--dry-run : Report what would be sent without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Notify the requester and approver before an approved exception expires';

    public function handle(ExceptionExpiryReminder $reminder): int
    {
        $days = $this->option('days');
        $days = ($days === null || $days === '')
            ? max(0, (int) config('exceptions.reminder_window_days', 14))
            : max(0, (int) $days);

        $dryRun = (bool) $this->option('dry-run');
        $report = $reminder->send($days, $dryRun);

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_merge(['generated_at' => now()->toIso8601String()], $report),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            return self::SUCCESS;
        }

        $this->table(
            ['Field', 'Value'],
            [
                ['Window', $days === 0 ? 'today' : 'next '.$days.' day(s)'],
                ['Expiring', $report['expiring']],
                ['Notified', $report['notified']],
                ['Deliveries', $report['deliveries']],
                ['Would notify (dry run)', $report['would_notify']],
                ['Skipped (already reminded)', $report['skipped']],
                ['Unrouted (no requester or approver)', $report['unrouted']],
                ['Dry run', $dryRun ? 'yes' : 'no'],
            ]
        );

        if ($report['unrouted'] > 0) {
            $this->warn("{$report['unrouted']} expiring exception(s) have no requester or approver and were not routed.");
        }

        if ($report['expiring'] === 0) {
            $this->info('Nothing to remind.');
        } elseif ($dryRun) {
            $this->info('Dry run: nothing was written.');
        } elseif ($report['notified'] === 0) {
            $this->info('No new reminders were sent.');
        } else {
            $this->info('Reminders sent.');
        }

        return self::SUCCESS;
    }
}
