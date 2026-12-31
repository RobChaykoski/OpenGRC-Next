<?php

return [
    'navigation' => 'Executive assurance',
    'title' => 'Executive assurance report',
    'description' => 'A single aggregate view of assurance, control effectiveness, risk, zero trust, DLP, detection efficacy and data governance. Every number is a snapshot, not a compliance certificate.',

    'actions' => [
        'download_pdf' => 'Download PDF',
        'governance' => 'Data governance report',
        'matrix' => 'Assurance matrix',
        'command_centre' => 'Command centre',
        'risks' => 'Risk register',
        'findings' => 'Findings',
    ],

    'generated' => 'Generated :time',
    'snapshot' => 'Catalog snapshot: :time',
    'no_catalog' => 'No catalog snapshot yet',

    'stats' => [
        'assurance' => 'Framework assurance score',
        'assurance_detail' => ':framework · :reviewed of :outcomes outcomes reviewed',
        'assurance_none' => 'No framework score computed yet',
        'controls' => 'Controls effective',
        'controls_detail' => ':effective effective · :partial partial · :ineffective ineffective · :unknown unknown',
        'findings' => 'Open findings',
        'findings_detail' => ':overdue overdue · :failed failed checks in 24h',
        'zero_trust' => 'Zero-trust coverage',
        'zero_trust_detail' => ':covered of :total services fully covered',
        'dlp' => 'DLP (24h)',
        'dlp_detail' => ':blocked blocked · :flagged flagged · :unreviewed unreviewed',
    ],

    'sections' => [
        'assurance' => 'Assurance and controls',
        'assurance_description' => 'Control and implementation effectiveness, validation health and framework assurance components.',
        'risks' => 'Risk register',
        'risks_description' => 'Active risks, high residual exposure, expired acceptances and the highest residual risks.',
        'zero_trust' => 'Zero trust and DLP',
        'zero_trust_description' => 'Identity, API, secrets, MFA, transport, telemetry and ownership coverage alongside aggregate DLP operations.',
        'governance' => 'Data governance',
        'governance_description' => 'Catalog classification, sensitive tables, SQL review state, data asset completeness and data-quality status.',
        'detection' => 'Detection efficacy',
        'detection_description' => 'Tested behavioural detection, investigation context and verified response outcomes. Coverage is of tested behaviours only; a missing population is Unknown.',
        'findings' => 'Open findings requiring attention',
        'findings_description' => 'Open findings ordered by due date; titles only, no raw evidence or DLP values.',
    ],

    'controls' => [
        'effective' => 'Effective',
        'partial' => 'Partial',
        'ineffective' => 'Ineffective',
        'unknown' => 'Unknown',
        'implementations' => 'Implementations',
        'audits_in_progress' => 'Audits in progress',
        'audits_completed' => 'Audits completed',
        'failed_checks' => 'Failed checks (24h)',
        'unknown_checks' => 'Unknown checks (24h)',
        'assurance_components' => 'Framework assurance components',
        'component' => 'Component',
        'weight' => 'Weight',
        'value' => 'Value',
        'weighted' => 'Weighted',
    ],

    'risks' => [
        'active' => 'Active risks',
        'high_residual' => 'High residual (≥15)',
        'expired_acceptances' => 'Expired acceptances',
        'top' => 'Highest residual risks',
        'name' => 'Risk',
        'residual' => 'Residual',
        'status' => 'Status',
        'empty' => 'No active risks recorded.',
    ],

    'zero_trust' => [
        'score' => 'Assurance coverage',
        'covered' => ':covered of :total services fully covered',
        'checks' => ':passed of :total checks passed',
        'gaps' => ':count services with gaps',
        'dimensions' => 'Dimension coverage',
        'dimension' => 'Dimension',
        'passed' => 'Passed',
        'total' => 'Total',
    ],

    'dlp' => [
        'blocked' => 'Blocked (24h)',
        'flagged' => 'Flagged (24h)',
        'critical_high' => 'Critical or high (24h)',
        'unreviewed' => 'Unreviewed findings',
        'active_policies' => 'Active policies',
        'overdue_policies' => 'Overdue reviews',
        'quality_rate' => 'False-positive rate (90d)',
        'quality_targets' => 'Targets met / above target / insufficient',
        'privacy' => 'Aggregate only: no content, matched values or reviewer notes.',
    ],

    'governance' => [
        'catalog_tables' => 'Catalog tables',
        'catalog_classified' => 'Classified tables',
        'catalog_sensitive' => 'Sensitive tables',
        'data_quality' => 'Data-quality tests',
        'sql_pending' => 'SQL reviews pending',
        'sql_accepted' => 'SQL reviews accepted',
        'assets_total' => 'Data assets',
        'assets_unowned' => 'Missing owner',
        'assets_unclassified' => 'Missing classification',
    ],

    'findings' => [
        'title' => 'Finding',
        'severity' => 'Severity',
        'due' => 'Due',
        'owner' => 'Owner',
        'empty' => 'No open findings.',
    ],

    'pdf' => [
        'title' => 'Executive assurance report',
        'confidential' => 'Internal use',
        'generated' => 'Generated',
        'boundary' => 'Aggregate-only snapshot. No credentials, SQL rows, DLP matched values, evidence content or reviewer notes are included.',
    ],
];
