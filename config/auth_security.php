<?php

$csv = static function (string $value): array {
    return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== ''));
};

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted local network
    |--------------------------------------------------------------------------
    |
    | A confirmed two-factor account signing in from the trusted LAN with no
    | risk signals does not have to enter the authenticator challenge. This is
    | a deliberate local-convenience policy; review the ADR before widening the
    | CIDR list. Requests with a non-LAN hop in X-Forwarded-For/X-Real-IP are
    | never treated as local.
    |
    */

    'trusted_lan' => [
        'enabled' => filter_var(env('AUTH_TRUSTED_LAN_ENABLED', true), FILTER_VALIDATE_BOOL),
        'cidrs' => $csv((string) env('AUTH_TRUSTED_LAN_CIDRS', '127.0.0.0/8,::1/128,172.16.16.0/24')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Risk signals
    |--------------------------------------------------------------------------
    |
    | Recent failed password attempts on the account or from the client IP
    | escalate a local sign-in back to a one-time code challenge.
    |
    */

    'risk' => [
        'failed_login_threshold' => max(1, (int) env('AUTH_RISK_FAILED_LOGIN_THRESHOLD', 3)),
        'failed_login_window_seconds' => max(60, (int) env('AUTH_RISK_FAILED_LOGIN_WINDOW_SECONDS', 600)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notification step-up code
    |--------------------------------------------------------------------------
    |
    | The code is sent to the existing SWOCTS ntfy publisher topic. When ntfy
    | is not configured, a real (non-log) mailer is used as a fallback if one
    | is configured. Codes are stored hashed and expire; they are never logged.
    |
    */

    'step_up' => [
        'code_ttl_seconds' => max(60, (int) env('AUTH_STEP_UP_CODE_TTL_SECONDS', 300)),
        'resend_seconds' => max(1, (int) env('AUTH_STEP_UP_RESEND_SECONDS', 30)),
        'max_attempts' => max(1, (int) env('AUTH_STEP_UP_MAX_ATTEMPTS', 5)),
        'notify_url' => (string) env('AUTH_NOTIFY_URL', env('NTFY_URL', '')),
        'notify_topic' => (string) env('AUTH_NOTIFY_TOPIC', env('NTFY_TOPIC', 'opengrc-alerts')),
        'notify_token' => (string) env('AUTH_NOTIFY_TOKEN', env('NTFY_TOKEN', '')),
        'notify_timeout_seconds' => max(1, (int) env('AUTH_NOTIFY_TIMEOUT_SECONDS', 5)),
    ],

];
