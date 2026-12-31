<?php

namespace App\Services\Endpoint;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Deterministic endpoint authorization evaluation (RBAC + attributes).
 *
 * Base roles and allowlisted job-function groups grant capabilities. Resource
 * client scope, write-role requirements and separation of duties are evaluated
 * after capability matching; unknown or missing attributes fail closed.
 */
class EndpointAuthorization
{
    /**
     * @return array<int, string>
     */
    public function mapGroups(array $groups): array
    {
        $normalized = [];
        foreach ($groups as $group) {
            if (is_string($group) && trim($group) !== '') {
                $normalized[] = strtolower(trim($group));
            }
        }
        $normalized = array_values(array_unique($normalized));

        $mapped = [];
        $allowlist = config('endpoint_agent.authorization.groups', []);
        if (is_array($allowlist)) {
            foreach (array_keys($allowlist) as $group) {
                if (in_array(strtolower((string) $group), $normalized, true)) {
                    $mapped[] = (string) $group;
                }
            }
        }

        return array_values(array_unique($mapped));
    }

    /**
     * @return array<int, string>
     */
    public function capabilitiesFor(User $user): array
    {
        if (method_exists($user, 'trashed') && $user->trashed()) {
            return [];
        }

        $caps = [];
        $roleCaps = config('endpoint_agent.authorization.role_capabilities', []);
        $role = $user->role()->value;
        if (is_array($roleCaps[$role] ?? null)) {
            $caps = array_merge($caps, $roleCaps[$role]);
        }

        $groupCaps = config('endpoint_agent.authorization.groups', []);
        foreach ($this->jobFunctions($user) as $group) {
            if (is_array($groupCaps[$group] ?? null)) {
                $caps = array_merge($caps, $groupCaps[$group]);
            }
        }

        $caps = array_values(array_unique(array_map('strval', $caps)));
        sort($caps);

        return $caps;
    }

    /**
     * @return array{allowed: bool, reason: string|null}
     */
    public function evaluate(User $user, string $ability, array $resource = [], array $environment = []): array
    {
        if (method_exists($user, 'trashed') && $user->trashed()) {
            return $this->deny('account is inactive');
        }

        $capabilities = $this->capabilitiesFor($user);
        if (! in_array('*', $capabilities, true) && ! in_array($ability, $capabilities, true)) {
            return $this->deny('missing capability');
        }

        $writeCapabilities = config('endpoint_agent.authorization.write_capabilities', []);
        if (is_array($writeCapabilities) && in_array($ability, $writeCapabilities, true) && ! $user->role()->canWrite()) {
            return $this->deny('role cannot write');
        }

        $clientId = isset($resource['client_id']) ? trim((string) $resource['client_id']) : '';
        if ($clientId !== '') {
            $reason = $this->scopeDenial($user, $clientId);
            if ($reason !== null) {
                return $this->deny($reason);
            }
        }

        if (($environment['require_fresh_mfa'] ?? true) === true) {
            $freshAbilities = config('endpoint_agent.authorization.fresh_mfa_abilities', []);
            if (is_array($freshAbilities) && in_array($ability, $freshAbilities, true)) {
                $minutes = max(1, (int) config('endpoint_agent.authorization.mfa_freshness_minutes', 15));
                $verifiedAt = $user->mfa_verified_at;
                if ($verifiedAt === null || $verifiedAt->lt(Carbon::now()->subMinutes($minutes))) {
                    return $this->deny('fresh multi-factor authentication is required');
                }
            }
        }

        if (in_array($ability, ['endpoint.update.approve', 'endpoint.update.reject'], true)
            && array_key_exists('requested_by', $resource)
            && $resource['requested_by'] !== null
            && (int) $resource['requested_by'] === (int) $user->getKey()) {
            return $this->deny('requester cannot approve their own change');
        }

        if (($environment['require_window_open'] ?? false) === true) {
            if (($resource['window_open'] ?? true) !== true) {
                return $this->deny('maintenance window is closed');
            }
        }

        return ['allowed' => true, 'reason' => null];
    }

    public function allows(User $user, string $ability, array $resource = [], array $environment = []): bool
    {
        return $this->evaluate($user, $ability, $resource, $environment)['allowed'];
    }

    /**
     * Null means unrestricted; an array limits the user to those client ids.
     *
     * @return array<int, string>|null
     */
    public function scopedClients(User $user): ?array
    {
        $scope = $user->client_scope;
        if (is_array($scope)) {
            return array_values(array_unique(array_filter(array_map(
                static fn ($value): string => trim((string) $value),
                $scope,
            ), static fn (string $value): bool => $value !== '')));
        }

        return null;
    }

    public function logDenial(?User $user, string $ability, string $reason): void
    {
        Log::warning('Endpoint authorization denied', [
            'user_id' => $user?->getKey(),
            'ability' => $ability,
            'reason' => $reason,
        ]);
    }

    /**
     * Clear, actionable message for an authenticated caller. Internal reason
     * codes stay in the log; the response explains what is missing and what to
     * ask for without exposing hidden rules or token data.
     */
    public function denialMessage(string $ability, ?string $reason): string
    {
        return match ($reason) {
            'missing capability' => 'Your account does not have the required capability ('.$ability.'). Ask an administrator to grant it or the matching job-function group.',
            'role cannot write' => 'Your role is read-only and cannot perform '.$ability.'. Ask an administrator for an editor or admin role.',
            'fresh multi-factor authentication is required' => 'A fresh multi-factor verification is required before this action. Verify MFA again and retry.',
            'requester cannot approve their own change' => 'You cannot approve or reject your own request. A different authorized approver must decide it.',
            'client scope is required' => 'Your account needs an assigned client scope before this action is allowed. Ask an administrator to set your client scope.',
            'client is outside the assigned scope' => 'This client is outside your assigned client scope.',
            'account is inactive' => 'This account is inactive. Contact an administrator.',
            default => 'You do not have permission to perform '.$ability.'. Ask an administrator to check your role or job-function groups.',
        };
    }

    /**
     * @return array<int, string>
     */
    private function jobFunctions(User $user): array
    {
        $raw = $user->job_functions;
        if (! is_array($raw)) {
            return [];
        }
        $allowlist = config('endpoint_agent.authorization.groups', []);
        $mapped = [];
        if (is_array($allowlist)) {
            foreach (array_keys($allowlist) as $group) {
                if (in_array($group, $raw, true)) {
                    $mapped[] = (string) $group;
                }
            }
        }

        return $mapped;
    }

    private function scopeDenial(User $user, string $clientId): ?string
    {
        $scopedGroups = config('endpoint_agent.authorization.scoped_groups', []);
        $isScopedGroup = false;
        if (is_array($scopedGroups)) {
            foreach ($scopedGroups as $group) {
                if (in_array($group, $this->jobFunctions($user), true)) {
                    $isScopedGroup = true;
                    break;
                }
            }
        }

        $scope = $this->scopedClients($user);
        if ($isScopedGroup && ($scope === null || $scope === [])) {
            return 'client scope is required';
        }
        if ($scope !== null && $scope !== [] && ! in_array($clientId, $scope, true)) {
            return 'client is outside the assigned scope';
        }

        return null;
    }

    /**
     * @return array{allowed: false, reason: string}
     */
    private function deny(string $reason): array
    {
        return ['allowed' => false, 'reason' => $reason];
    }
}
