<?php

namespace App\Services\Data;

use App\Models\CanonicalFramework;
use App\Models\Risk;
use App\Models\User;
use App\Services\Assurance\BeyondBaselineReport;
use App\Services\Dashboard\DashboardData;

/**
 * Board/executive snapshot combining the existing programme, risk, zero-trust,
 * DLP and data-governance aggregates. It never exposes raw control evidence,
 * secrets, SQL credentials, rows or DLP matched values.
 */
final class ExecutiveAssuranceReport
{
    public function __construct(
        private readonly DashboardData $dashboard,
        private readonly DataGovernanceReport $governance,
        private readonly BeyondBaselineReport $beyondBaseline,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(?User $user = null): array
    {
        $user ??= User::query()->orderBy('id')->first();
        $dashboard = $user !== null ? $this->dashboard->forUser($user) : [];
        $commandCentre = is_array($dashboard['command_centre'] ?? null) ? $dashboard['command_centre'] : [];
        $governance = $this->governance->build();

        $risks = Risk::query()
            ->where('is_active', true)
            ->orderByDesc('residual_risk')
            ->limit(10)
            ->get(['id', 'code', 'name', 'status', 'residual_likelihood', 'residual_impact', 'residual_risk', 'acceptance_expires_at']);

        $openRisks = Risk::query()->where('is_active', true)->count();
        $highRisks = Risk::query()
            ->where('is_active', true)
            ->where('residual_risk', '>=', 15)
            ->count();
        $expiredAcceptances = Risk::query()->where('is_active', true)->acceptanceExpired()->count();

        $framework = is_array($dashboard['assurance'] ?? null) ? ($dashboard['assurance']['framework'] ?? null) : null;

        if (! is_string($framework) || $framework === '') {
            $framework = CanonicalFramework::query()->orderBy('priority')->value('code');
        }

        $beyondBaseline = is_string($framework) && $framework !== ''
            ? $this->beyondBaseline->forFramework($framework)
            : null;

        return [
            'generated_at' => now(),
            'assurance' => $dashboard['assurance'] ?? null,
            'stats' => $dashboard['stats'] ?? [],
            'controls' => $dashboard['controls'] ?? [],
            'implementations' => $dashboard['implementations'] ?? [],
            'failed_checks' => (int) ($dashboard['failed_checks'] ?? 0),
            'unknown_checks' => (int) ($dashboard['unknown_checks'] ?? 0),
            'detection' => $dashboard['detection'] ?? null,
            'beyond_baseline' => $beyondBaseline,
            'open_findings' => (int) ($dashboard['open_findings'] ?? 0),
            'overdue_findings' => (int) ($dashboard['overdue_findings'] ?? 0),
            'recent_findings' => is_array($dashboard['findings'] ?? null) ? array_slice($dashboard['findings'], 0, 10) : [],
            'zero_trust' => $commandCentre['zero_trust'] ?? [],
            'dlp' => $commandCentre['dlp'] ?? [],
            'governance' => $governance,
            'risks' => [
                'active' => $openRisks,
                'high_residual' => $highRisks,
                'expired_acceptances' => $expiredAcceptances,
                'top' => $risks,
            ],
        ];
    }
}
