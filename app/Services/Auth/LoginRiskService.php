<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Decide whether a sign-in can use the trusted-LAN second-factor exemption
 * or needs a step-up verification code.
 *
 * The checks fail closed: an empty or malformed proxy chain is not local.
 */
class LoginRiskService
{
    /**
     * A request is local only when every hop known to us is in the configured
     * LAN CIDRs. NPM appends the real client address to X-Forwarded-For, so a
     * spoofed earlier entry cannot turn an external request into a local one.
     */
    public function isTrustedLanRequest(Request $request): bool
    {
        if (! (bool) config('auth_security.trusted_lan.enabled', true)) {
            return false;
        }

        $cidrs = (array) config('auth_security.trusted_lan.cidrs', []);

        if ($cidrs === []) {
            return false;
        }

        $candidates = $this->clientIpCandidates($request);

        if ($candidates === []) {
            return false;
        }

        foreach ($candidates as $ip) {
            if (! $this->ipInCidrs($ip, $cidrs)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    public function riskReasons(Request $request, ?User $user = null): array
    {
        $reasons = [];

        if (! $this->isTrustedLanRequest($request)) {
            $reasons[] = 'untrusted_network';
        }

        if ($user && $this->recentFailures($request, $user) >= max(1, (int) config('auth_security.risk.failed_login_threshold', 3))) {
            $reasons[] = 'recent_failed_logins';
        }

        return $reasons;
    }

    public function canSkipSecondFactor(Request $request, User $user): bool
    {
        return $this->isTrustedLanRequest($request)
            && $this->riskReasons($request, $user) === [];
    }

    public function recordFailedLogin(Request $request, ?string $email = null, ?User $user = null): void
    {
        $ttl = max(60, (int) config('auth_security.risk.failed_login_window_seconds', 600));

        foreach ($this->failureKeys($request, $email, $user) as $key) {
            $current = (int) Cache::get($key, 0);
            Cache::put($key, $current + 1, now()->addSeconds($ttl));
        }
    }

    public function clearFailures(Request $request, User $user): void
    {
        foreach ($this->failureKeys($request, $user->email, $user) as $key) {
            Cache::forget($key);
        }
    }

    protected function recentFailures(Request $request, User $user): int
    {
        $max = 0;

        foreach ($this->failureKeys($request, $user->email, $user) as $key) {
            $max = max($max, (int) Cache::get($key, 0));
        }

        return $max;
    }

    /**
     * @return array<int, string>
     */
    protected function failureKeys(Request $request, ?string $email, ?User $user = null): array
    {
        $keys = [];

        if ($ip = $this->primaryClientIp($request)) {
            $keys[] = 'auth-risk:ip:'.hash('sha256', $ip);
        }

        if ($user?->getKey()) {
            $keys[] = 'auth-risk:user:'.$user->getKey();
        }

        if (filled($email)) {
            $keys[] = 'auth-risk:email:'.hash('sha256', strtolower(trim((string) $email)));
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return array<int, string>
     */
    protected function clientIpCandidates(Request $request): array
    {
        $candidates = [];

        $remote = trim((string) $request->server('REMOTE_ADDR', ''));
        if ($remote !== '') {
            $candidates[] = $remote;
        }

        $forwarded = trim((string) $request->header('X-Forwarded-For', ''));
        if ($forwarded !== '') {
            foreach (explode(',', $forwarded) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $candidates[] = $part;
                }
            }
        }

        $realIp = trim((string) $request->header('X-Real-IP', ''));
        if ($realIp !== '') {
            $candidates[] = $realIp;
        }

        $normalised = array_map(fn (string $ip): string => $this->normaliseIp($ip), $candidates);

        return array_values(array_unique(array_filter($normalised, fn (string $ip): bool => $ip !== '')));
    }

    protected function primaryClientIp(Request $request): ?string
    {
        return $this->clientIpCandidates($request)[0] ?? null;
    }

    protected function normaliseIp(string $ip): string
    {
        $ip = trim($ip, " \t\n\r\0\x0B\"");

        if (str_starts_with($ip, '[') && str_ends_with($ip, ']')) {
            $ip = substr($ip, 1, -1);
        }

        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $ip, $matches) === 1) {
            $ip = $matches[1];
        }

        if (str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ip = substr($ip, 7);
        }

        return $ip;
    }

    /**
     * @param  array<int, string>  $cidrs
     */
    protected function ipInCidrs(string $ip, array $cidrs): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        try {
            return IpUtils::checkIp($ip, $cidrs);
        } catch (\Throwable) {
            return false;
        }
    }
}
