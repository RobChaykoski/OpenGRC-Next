<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Exception expiry reminders
    |--------------------------------------------------------------------------
    |
    | How many days before an approved exception expires the requester and
    | approver are reminded. Zero means "today only"; the command also accepts
    | its own --days option for a one-off run.
    |
    | This is a reminder, not an extension: the expiry command still marks the
    | exception Expired on the date, and re-approval is a new decision.
    |
    */

    'reminder_window_days' => (int) env('EXCEPTION_REMINDER_DAYS', 14),

];
