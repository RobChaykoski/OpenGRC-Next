<?php

namespace App\Services;

use App\Enums\ExceptionStatus;
use App\Filament\Resources\ExceptionResource;
use App\Models\ExceptionRecord;
use App\Models\User;
use App\Notifications\DropdownNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Remind the people accountable for an approved exception that it is about to
 * expire.
 *
 * The reminder goes to the requester and the approver in the notification bell
 * the panel already polls, so it does not depend on a mail server the programme
 * may not watch. Each exception is reminded at most once per expiration date;
 * the dedupe marker is a cache entry, so a cache flush can repeat a reminder but
 * never drops one.
 *
 * The message carries the exception name, the subject label and type, and the
 * date only. Justification, risk assessment and compensating controls stay on
 * the record, so a reminder never becomes a second copy of the evidence. A
 * reminder is not an extension: the expiry command still marks the exception
 * Expired on the date.
 */
final class ExceptionExpiryReminder
{
    public const DEDUPE_TTL_DAYS = 90;

    /**
     * @return array{
     *     window_days: int,
     *     expiring: int,
     *     notified: int,
     *     deliveries: int,
     *     would_notify: int,
     *     skipped: int,
     *     unrouted: int,
     *     dry_run: bool
     * }
     */
    public function send(int $days, bool $dryRun = false): array
    {
        $days = max(0, $days);
        $today = CarbonImmutable::today();
        $windowEnd = $today->addDays($days)->toDateString();

        $report = [
            'window_days' => $days,
            'expiring' => 0,
            'notified' => 0,
            'deliveries' => 0,
            'would_notify' => 0,
            'skipped' => 0,
            'unrouted' => 0,
            'dry_run' => $dryRun,
        ];

        ExceptionRecord::query()
            ->with(['subject', 'requester', 'approver'])
            ->where('status', ExceptionStatus::Approved)
            ->whereNotNull('expiration_date')
            ->whereDate('expiration_date', '>=', $today->toDateString())
            ->whereDate('expiration_date', '<=', $windowEnd)
            ->orderBy('expiration_date')
            ->each(function (ExceptionRecord $exception) use (&$report, $today, $dryRun): void {
                $report['expiring']++;

                $expires = CarbonImmutable::parse($exception->expiration_date->toDateString())->startOfDay();
                $remaining = (int) $today->diffInDays($expires);
                $recipients = $this->recipients($exception);

                if ($recipients->isEmpty()) {
                    $report['unrouted']++;

                    return;
                }

                $key = sprintf(
                    'opengrc.exception-reminder.%s.%s',
                    (string) $exception->getKey(),
                    $expires->toDateString(),
                );

                if (Cache::has($key)) {
                    $report['skipped']++;

                    return;
                }

                if ($dryRun) {
                    $report['would_notify']++;

                    return;
                }

                $notification = $this->notification($exception, $expires, $remaining);

                foreach ($recipients as $recipient) {
                    $recipient->notify($notification);
                }

                Cache::put($key, true, $today->addDays(self::DEDUPE_TTL_DAYS));
                $report['notified']++;
                $report['deliveries'] += $recipients->count();
            });

        return $report;
    }

    /**
     * The requester and the approver, each at most once.
     *
     * @return Collection<int, User>
     */
    private function recipients(ExceptionRecord $exception): Collection
    {
        return collect([$exception->requester, $exception->approver])
            ->filter(fn (?User $user): bool => $user !== null)
            ->unique(fn (User $user): int|string => $user->getKey())
            ->values();
    }

    private function notification(
        ExceptionRecord $exception,
        CarbonImmutable $expires,
        int $remaining,
    ): DropdownNotification {
        $label = trim((string) $exception->name);
        $label = $label === '' ? 'Exception #'.$exception->getKey() : $label;

        return new DropdownNotification(
            title: (string) __('exception.reminder.'.($remaining === 0 ? 'expires_today_title' : 'expiring_title')),
            body: $remaining === 0
                ? (string) __('exception.reminder.expires_today_body', [
                    'label' => $label,
                    'subject' => $exception->subjectLabel(),
                    'type' => $exception->subjectTypeLabel(),
                    'date' => $expires->toDateString(),
                ])
                : trans_choice('exception.reminder.body', $remaining, [
                    'label' => $label,
                    'subject' => $exception->subjectLabel(),
                    'type' => $exception->subjectTypeLabel(),
                    'date' => $expires->toDateString(),
                    'days' => $remaining,
                ]),
            icon: $remaining === 0 ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-clock',
            color: $remaining === 0 ? 'danger' : 'warning',
            actionUrl: ExceptionResource::getUrl('view', ['record' => $exception], panel: 'app'),
            actionLabel: (string) __('exception.reminder.action'),
        );
    }
}
