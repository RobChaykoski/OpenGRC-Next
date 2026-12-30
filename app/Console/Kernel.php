<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Bound growth of personal data in the activity log. The retention
        // window is delete_records_older_than_days in config/activitylog.php.
        $schedule->command('activitylog:clean')->daily();

        // Generate recurring checklists daily at 6:00 AM
        $schedule->command('checklists:generate-recurring')->dailyAt('06:00');

        // Record one assurance snapshot per framework per day so the score has
        // a trend; re-running the command updates the same day's row.
        $schedule->command('opengrc:assurance:snapshot')->dailyAt('06:15');

        // An approved exception past its expiry is no longer valid. Do this
        // before the working day so the register and policy views are honest.
        $schedule->command('opengrc:exceptions:expire')->dailyAt('00:10');

        // Explicit report expiry, separate from a report's covered period.
        $schedule->command('opengrc:attestations:expire')->dailyAt('00:15');

        // Privacy response clocks. A request that goes overdue is a compliance
        // event, not a quiet date change.
        $schedule->command('opengrc:privacy:deadlines')->dailyAt('00:20');

        // Machine credentials: surface expiry and rotation without touching the
        // secret store. Rotation stays a human action.
        $schedule->command('opengrc:identities:review')->dailyAt('00:25');

        // A risk acceptance is a dated decision, not a permanent state.
        $schedule->command('opengrc:risks:acceptance')->dailyAt('00:30');

        // A pending control attestation past its due date is no longer a valid
        // confirmation; mark it expired without changing the owner's statement.
        $schedule->command('opengrc:controls:attestations:expire')->dailyAt('00:35');

        // A recorded test date nobody acts on is a report, not a control. Nudge
        // each owner when a test enters the window and when it lapses; the
        // reminder dedupes per stage and test date, so a daily run stays quiet.
        $schedule->command('opengrc:controls:testing:notify')->dailyAt('07:00')->withoutOverlapping();

        // An exception that lapses unnoticed is a gap discovered at audit time.
        // Remind the requester and approver inside the window; the reminder
        // dedupes per exception and expiration date, and never extends the date.
        $schedule->command('opengrc:exceptions:notify')->dailyAt('07:05')->withoutOverlapping();

        // Just-in-time grants are minute-scale. Revocation is event-driven; this
        // is the fail-safe when the event never arrives (ADR 0049).
        $schedule->command('opengrc:access:expire-grants')->everyFiveMinutes();
        $schedule->command('opengrc:openbao:checkouts:expire')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('opengrc:dlp:expire-suppressions')->dailyAt('00:40');

        // Network posture documents arrive in the private drop folder. Ingest
        // what is waiting on a short cadence; the command locks and moves each
        // file so a rerun cannot process it twice.
        $schedule->command('opengrc:network:ingest:dir')
            ->everyFifteenMinutes()
            ->withoutOverlapping();

        // STIG checklists/scans and Nessus scans arrive in their own private
        // drop folders. Use the same short cadence and per-run lock; a missing
        // folder is a no-op so the schedule can ship before the first scan.
        $schedule->command('opengrc:stig:ingest:dir')
            ->everyFifteenMinutes()
            ->withoutOverlapping();
        $schedule->command('opengrc:nessus:ingest:dir')
            ->everyFifteenMinutes()
            ->withoutOverlapping();

        // Machine evidence is only useful if it is current. Collect every
        // enabled read-only source hourly, before the assurance snapshot reads
        // the latest measurements. A deployment with no sources is a no-op, so
        // the schedule can ship ahead of the first connector.
        $schedule->command('opengrc:evidence:collect')
            ->hourlyAt(15)
            ->withoutOverlapping();

        // Rules are only useful if they run. Validate after collection and after
        // the network posture drop folder has had time to land, so a rule result
        // exists before the assurance snapshot reads it.
        $schedule->command('opengrc:evidence:validate')
            ->hourlyAt(45)
            ->withoutOverlapping();

        // The dashboard reads the latest outcome metric snapshot. Warm it after
        // validation so a number is never computed from last night's evidence
        // while the ledger already holds a newer measurement.
        $schedule->command('opengrc:metrics:refresh')
            ->hourlyAt(50)
            ->withoutOverlapping();

        // Keep the data-asset register aligned with the catalog after the
        // daily OpenMetadata ingestion. Source-managed metadata is refreshed;
        // human-entered risk and ownership fields are preserved.
        $schedule->command('opengrc:openmetadata:sync')
            ->dailyAt('04:15')
            ->withoutOverlapping();

        // A hash chain nobody checks is a claim, not a control. Persist a run per
        // chain so a broken chain alerts and a stopped schedule is visible on the
        // dashboard instead of staying silently green.
        $schedule->command('opengrc:integrity:verify')
            ->dailyAt('01:00')
            ->withoutOverlapping();

        // Retention disposal is opt-in: without a configured policy and the
        // explicit apply switch this is a dry run/no-op. Legal holds always
        // take precedence (ADR 0072).
        $schedule->command('opengrc:evidence:retention'.(config('evidence.retention_scheduled_apply') ? ' --apply' : ''))
            ->dailyAt('02:15')
            ->withoutOverlapping();

        // API conversation metadata is an operational log, not evidence. Keep
        // its growth bounded by the configured retention window.
        $schedule->command('opengrc:api-conversations:prune')
            ->dailyAt('02:30')
            ->withoutOverlapping();

        // Keep the command centre service health grid current. Probes are
        // allowlisted, unauthenticated health checks; they never send secrets.
        $schedule->command('opengrc:command-centre:probe')
            ->everyFiveMinutes()
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
