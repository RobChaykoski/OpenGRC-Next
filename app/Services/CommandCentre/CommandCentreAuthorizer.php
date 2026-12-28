<?php

namespace App\Services\CommandCentre;

use App\Models\User;

/**
 * Hybrid RBAC + ABAC + PBAC policy decision point for the command centre.
 *
 * RBAC: the existing three-role model (viewer, editor, admin) gives the base
 * capability ceiling.
 *
 * ABAC: service attributes (owner, criticality, category, environment) and
 * user attributes (role, email ownership, confirmed MFA) refine access.
 *
 * PBAC: explicit allow/deny rules are evaluated for every action with default
 * deny, obligations (MFA, dual control) and separation-of-duties constraints.
 * The resulting decision is explainable and is returned with its reason key.
 */
class CommandCentreAuthorizer
{
    public const ACTIONS = [
        'view',
        'view_audit',
        'probe_services',
        'run_validation',
        'run_collection',
        'sync_openbao',
        'manage_integrations',
        'open_admin_console',
        'run_maintenance',
        'destructive',
    ];

    /**
     * @return array<string, mixed>|null
     */
    public function service(?string $key): ?array
    {
        if ($key === null || $key === '') {
            return null;
        }

        $services = config('command_centre.services', []);
        $service = is_array($services) ? ($services[$key] ?? null) : null;

        return is_array($service) ? $service : null;
    }

    public function decide(?User $user, string $action, ?string $serviceKey = null): PolicyDecision
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return new PolicyDecision(false, 'unknown_action', 'pbac');
        }

        if ($user === null) {
            return new PolicyDecision(false, 'unauthenticated', 'rbac');
        }

        $role = $user->role();
        $service = $this->service($serviceKey);

        if ($serviceKey !== null && $service === null) {
            return new PolicyDecision(false, 'unknown_service', 'pbac');
        }

        $mfa = $this->hasConfirmedMfa($user);

        return match ($action) {
            'view' => new PolicyDecision(true, 'allowed_role', 'rbac'),

            'view_audit' => $role->canManage()
                ? new PolicyDecision(true, 'allowed_rbac', 'rbac')
                : new PolicyDecision(false, 'editor_safe_only', 'rbac'),

            'probe_services' => $role->canWrite()
                ? new PolicyDecision(true, 'allowed_safe', 'rbac')
                : new PolicyDecision(false, 'viewer_read_only', 'rbac'),

            'run_validation', 'run_collection' => $this->adminWithMfa($role->canManage(), $mfa, 'allowed_admin_mfa'),

            'sync_openbao' => $this->adminWithMfa($role->canManage(), $mfa, 'allowed_admin_mfa'),

            'manage_integrations' => $this->adminWithMfa($role->canManage(), $mfa, 'allowed_admin_mfa'),

            'open_admin_console' => $this->decideAdminConsole($user, $role->canManage(), $role->canWrite(), $mfa, $service),

            'run_maintenance' => $this->decideMaintenance($user, $role->canManage(), $mfa, $service),

            'destructive' => $this->decideDestructive($user, $role->canManage(), $mfa, $service),

            default => new PolicyDecision(false, 'unknown_action', 'pbac'),
        };
    }

    public function can(?User $user, string $action, ?string $serviceKey = null): bool
    {
        return $this->decide($user, $action, $serviceKey)->allowed;
    }

    public function isOwner(User $user, ?array $service): bool
    {
        if ($service === null) {
            return false;
        }

        $owner = strtolower(trim((string) ($service['owner_email'] ?? '')));

        return $owner !== '' && strcasecmp($owner, (string) $user->email) === 0;
    }

    public function requiresMfaForService(?array $service): bool
    {
        if ($service === null) {
            return false;
        }

        return in_array($service['criticality'] ?? 'medium', ['critical', 'high'], true)
            || in_array($service['category'] ?? '', ['identity', 'secrets'], true);
    }

    private function hasConfirmedMfa(User $user): bool
    {
        return method_exists($user, 'hasConfirmedTwoFactor') && $user->hasConfirmedTwoFactor();
    }

    private function adminWithMfa(bool $isAdmin, bool $mfa, string $allowedReason): PolicyDecision
    {
        if (! $isAdmin) {
            return new PolicyDecision(false, 'editor_safe_only', 'rbac');
        }

        if (! $mfa) {
            return new PolicyDecision(false, 'mfa_required', 'obligation', ['mfa']);
        }

        return new PolicyDecision(true, $allowedReason, 'rbac');
    }

    /**
     * @param  array<string, mixed>|null  $service
     */
    private function decideAdminConsole(User $user, bool $isAdmin, bool $canWrite, bool $mfa, ?array $service): PolicyDecision
    {
        if (! $isAdmin && ! $canWrite) {
            return new PolicyDecision(false, 'viewer_read_only', 'rbac');
        }

        if ($service === null) {
            return new PolicyDecision(false, 'unknown_service', 'pbac');
        }

        $isOwner = $this->isOwner($user, $service);

        if (! $isAdmin && ! $isOwner) {
            return new PolicyDecision(false, 'owner_required', 'abac');
        }

        if ($this->requiresMfaForService($service) && ! $mfa) {
            return new PolicyDecision(false, 'mfa_required', 'obligation', ['mfa']);
        }

        return new PolicyDecision(
            true,
            $isAdmin ? 'allowed_admin_mfa' : 'allowed_abac',
            $isAdmin ? 'rbac' : 'abac',
            $isAdmin && $this->requiresMfaForService($service) ? ['mfa'] : [],
        );
    }

    /**
     * @param  array<string, mixed>|null  $service
     */
    private function decideMaintenance(User $user, bool $isAdmin, bool $mfa, ?array $service): PolicyDecision
    {
        if (! $isAdmin) {
            return new PolicyDecision(false, 'editor_safe_only', 'rbac');
        }

        if (! $mfa) {
            return new PolicyDecision(false, 'mfa_required', 'obligation', ['mfa']);
        }

        if ($service === null) {
            return new PolicyDecision(false, 'unknown_service', 'pbac');
        }

        if ($this->isOwner($user, $service)) {
            return new PolicyDecision(false, 'sod_owner', 'sod');
        }

        return new PolicyDecision(true, 'allowed_admin_mfa', 'rbac', ['mfa']);
    }

    /**
     * @param  array<string, mixed>|null  $service
     */
    private function decideDestructive(User $user, bool $isAdmin, bool $mfa, ?array $service): PolicyDecision
    {
        if (! $isAdmin) {
            return new PolicyDecision(false, 'editor_safe_only', 'rbac');
        }

        if (! $mfa) {
            return new PolicyDecision(false, 'mfa_required', 'obligation', ['mfa']);
        }

        if ($service === null) {
            return new PolicyDecision(false, 'unknown_service', 'pbac');
        }

        if ($this->isOwner($user, $service)) {
            return new PolicyDecision(false, 'sod_owner', 'sod');
        }

        // Even a non-owner admin cannot execute a destructive action alone:
        // dual control is required until an independent approval workflow exists.
        return new PolicyDecision(false, 'dual_control', 'sod', ['dual_control']);
    }
}
