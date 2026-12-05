<?php

use App\Services\Metrics\Resolvers\AssetCoverageResolver;
use App\Services\Metrics\Resolvers\AwarenessFailureRateResolver;
use App\Services\Metrics\Resolvers\PatchComplianceResolver;
use App\Services\Metrics\Resolvers\PolicyAcceptanceResolver;

return [

    /*
    |--------------------------------------------------------------------------
    | Outcome metrics
    |--------------------------------------------------------------------------
    |
    | A metric is a projection over evidence and registers, never a second
    | source of truth. Business labels, sentences and compliance mappings live
    | in lang/en/outcomes.php and the control crosswalk, not in this file.
    |
    | comparison: gte when higher is better, lte when lower is better.
    | good_at/watch_at are compared against `value` in the configured unit.
    |
    */

    'refresh_minutes' => (int) env('OUTCOME_METRICS_REFRESH_MINUTES', 15),

    'metrics' => [

        'assets.coverage' => [
            'enabled' => true,
            'domain' => 'assets',
            'resolver' => AssetCoverageResolver::class,
            'unit' => 'percent',
            'comparison' => 'gte',
            'good_at' => 95,
            'watch_at' => 80,
            'freshness_hours' => 48,
            'practice' => 'asset-inventory',
            'frameworks' => ['SOC 2', 'ISO 27001', 'NIST CSF', 'CIS Controls'],
            'action_route' => 'filament.app.pages.missed-assets',
        ],

        'patching.pending' => [
            'enabled' => true,
            'domain' => 'patching',
            'resolver' => PatchComplianceResolver::class,
            'unit' => 'count',
            'comparison' => 'lte',
            'good_at' => 0,
            'watch_at' => 5,
            'freshness_hours' => 48,
            'practice' => 'patch-management',
            'frameworks' => ['SOC 2', 'ISO 27001', 'NIST CSF', 'CIS Controls'],
            'action_route' => 'filament.app.pages.missed-assets',
        ],

        'governance.policy_acceptance' => [
            'enabled' => true,
            'domain' => 'governance',
            'resolver' => PolicyAcceptanceResolver::class,
            'unit' => 'percent',
            'comparison' => 'gte',
            'good_at' => 95,
            'watch_at' => 85,
            'freshness_hours' => 24,
            'practice' => 'policy-acknowledgement',
            'frameworks' => ['SOC 2', 'ISO 27001', 'NIST CSF', 'CIS Controls'],
            'action_route' => 'filament.app.resources.policies.index',
        ],

        'awareness.phishing_failure_rate' => [
            'enabled' => true,
            'domain' => 'awareness',
            'resolver' => AwarenessFailureRateResolver::class,
            'unit' => 'percent',
            'comparison' => 'lte',
            'good_at' => 5,
            'watch_at' => 10,
            'freshness_hours' => 4320,
            'practice' => 'run-awareness-simulations',
            'frameworks' => ['SOC 2', 'ISO 27001', 'NIST CSF', 'CIS Controls'],
            'action_route' => 'filament.app.resources.evidence-records.index',
        ],

    ],

];
