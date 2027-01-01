<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Issue and verify a short-lived one-time code for risk-based sign-in step-up.
 *
 * Codes are stored as HMACs, single-use, attempt-limited, and never written to
 * logs or provenance. Delivery uses the existing SWOCTS ntfy publisher topic;
 * a real mailer is a fallback only when ntfy is not configured/fails.
 */
class StepUpCodeService
{
    public function isConfigured(): bool
    {
        return filled(config('auth_security.step_up.notify_url'))
            && filled(config('auth_security.step_up.notify_topic'))
            && filled(config('auth_security.step_up.notify_token'));
    }

    /**
     * @param  array<int, string>  $reasons
     * @return array{ok: bool, throttled: bool, retry_after: int, error: ?string}
     */
    public function send(User $user, array $reasons = [], bool $force = false): array
    {
        $resendSeconds = max(1, (int) config('auth_security.step_up.resend_seconds', 30));
        $sentAtKey = $this->sentAtKey($user);
        $codeKey = $this->codeKey($user);
        $sentAt = Cache::get($sentAtKey);
        $hasActiveCode = Cache::has($codeKey);

        if (! $force && $hasActiveCode) {
            return ['ok' => true, 'throttled' => false, 'retry_after' => 0, 'error' => null];
        }

        if ($force && $hasActiveCode && is_numeric($sentAt) && (time() - (int) $sentAt) < $resendSeconds) {
            return [
                'ok' => false,
                'throttled' => true,
                'retry_after' => $resendSeconds - (time() - (int) $sentAt),
                'error' => 'throttled',
            ];
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $delivery = $this->deliver($user, $code, $reasons);

        if (! $delivery['ok']) {
            Log::warning('auth.step_up_code_not_delivered', [
                'user_id' => $user->getKey(),
                'channel' => $delivery['channel'],
            ]);

            return ['ok' => false, 'throttled' => false, 'retry_after' => 0, 'error' => 'delivery_failed'];
        }

        $ttl = max(60, (int) config('auth_security.step_up.code_ttl_seconds', 300));

        Cache::put($codeKey, $this->hash($code), now()->addSeconds($ttl));
        Cache::put($sentAtKey, time(), now()->addSeconds($ttl));
        Cache::forget($this->attemptsKey($user));

        Log::info('auth.step_up_code_sent', [
            'user_id' => $user->getKey(),
            'channel' => $delivery['channel'],
            'reasons' => array_values($reasons),
        ]);

        return ['ok' => true, 'throttled' => false, 'retry_after' => 0, 'error' => null];
    }

    public function verify(User $user, string $code): bool
    {
        $normalised = preg_replace('/[\s-]+/', '', trim($code)) ?? '';

        if (preg_match('/^\d{6}$/', $normalised) !== 1) {
            return false;
        }

        $stored = Cache::get($this->codeKey($user));

        if (! is_string($stored) || $stored === '') {
            return false;
        }

        $maxAttempts = max(1, (int) config('auth_security.step_up.max_attempts', 5));
        $attemptsKey = $this->attemptsKey($user);
        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= $maxAttempts) {
            return false;
        }

        if (! hash_equals($stored, $this->hash($normalised))) {
            Cache::put($attemptsKey, $attempts + 1, now()->addSeconds(300));

            return false;
        }

        Cache::forget($this->codeKey($user));
        Cache::forget($this->sentAtKey($user));
        Cache::forget($attemptsKey);

        return true;
    }

    public function hasActiveCode(User $user): bool
    {
        return Cache::has($this->codeKey($user));
    }

    /**
     * @param  array<int, string>  $reasons
     * @return array{ok: bool, channel: string}
     */
    protected function deliver(User $user, string $code, array $reasons): array
    {
        $message = $this->message($code, $reasons);

        if ($this->isConfigured()) {
            try {
                $url = rtrim((string) config('auth_security.step_up.notify_url'), '/');
                $topic = trim((string) config('auth_security.step_up.notify_topic'), '/');

                $response = Http::timeout(max(1, (int) config('auth_security.step_up.notify_timeout_seconds', 5)))
                    ->withToken((string) config('auth_security.step_up.notify_token'))
                    ->withHeaders([
                        'Title' => 'SWOCTS sign-in code',
                        'Priority' => 'high',
                        'Tags' => 'key',
                    ])
                    ->post($url.'/'.$topic, $message);

                if ($response->successful()) {
                    return ['ok' => true, 'channel' => 'notifications'];
                }

                Log::warning('auth.step_up_notify_failed', [
                    'user_id' => $user->getKey(),
                    'status' => $response->status(),
                ]);
            } catch (Throwable $exception) {
                Log::warning('auth.step_up_notify_failed', [
                    'user_id' => $user->getKey(),
                    'error' => class_basename($exception),
                ]);
            }
        }

        if (config('mail.default') && config('mail.default') !== 'log' && filled($user->email)) {
            try {
                Mail::raw($message, function ($mail) use ($user): void {
                    $mail->to($user->email)->subject('SWOCTS sign-in verification code');
                });

                return ['ok' => true, 'channel' => 'email'];
            } catch (Throwable $exception) {
                Log::warning('auth.step_up_email_failed', [
                    'user_id' => $user->getKey(),
                    'error' => class_basename($exception),
                ]);
            }
        }

        return ['ok' => false, 'channel' => 'none'];
    }

    /**
     * @param  array<int, string>  $reasons
     */
    protected function message(string $code, array $reasons): string
    {
        $why = '';

        if (in_array('untrusted_network', $reasons, true)) {
            $why = 'Reason: sign-in from outside the local network.';
        } elseif (in_array('recent_failed_logins', $reasons, true)) {
            $why = 'Reason: recent failed sign-in attempts on this account or network.';
        }

        return implode("\n", array_filter([
            'SWOCTS sign-in verification code: '.$code,
            'This code expires in '.(int) ceil(max(60, (int) config('auth_security.step_up.code_ttl_seconds', 300)) / 60).' minutes.',
            $why,
            'If you did not try to sign in, do not share this code and change your password.',
        ]));
    }

    protected function codeKey(User $user): string
    {
        return 'auth-stepup:code:'.$user->getKey();
    }

    protected function sentAtKey(User $user): string
    {
        return 'auth-stepup:sent-at:'.$user->getKey();
    }

    protected function attemptsKey(User $user): string
    {
        return 'auth-stepup:attempts:'.$user->getKey();
    }

    protected function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
