<?php

use App\Models\Practice;

return [

    /*
    |--------------------------------------------------------------------------
    | Required language layers
    |--------------------------------------------------------------------------
    |
    | A layer is either required or optional for an entity. The publishing gate
    | only checks the entity's required layers; optional layers are still
    | visible when present.
    |
    */

    'entity_requirements' => [
        Practice::class => ['business', 'operational', 'technical', 'compliance'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Required content per layer
    |--------------------------------------------------------------------------
    |
    | title and description are columns on language_contents. Everything else
    | lives in the content JSON. An array inside the list means "any one of".
    |
    */

    'required_content' => [
        'business' => ['risk', 'impact'],
        'operational' => ['actions', 'proof_examples', 'estimated_effort', 'estimated_time'],
        'technical' => [['technologies', 'configuration_requirements']],
        'compliance' => [['controls', 'mappings']],
    ],

    /*
    |--------------------------------------------------------------------------
    | Jargon that needs a translation
    |--------------------------------------------------------------------------
    */

    'banned_terms' => [
        'control effectiveness' => 'how well it works',
        'residual risk' => 'remaining risk',
        'risk treatment' => 'improvement plan',
        'compensating control' => 'alternative protection',
        'nonconformity' => 'gap',
        'governance artifact' => 'document',
        'control objective' => 'goal',
        'safeguard' => 'protection',
        'deficiency' => 'gap',
        'remediation' => 'fix',
    ],

    /*
    |--------------------------------------------------------------------------
    | Acronyms that must be expanded on first use
    |--------------------------------------------------------------------------
    */

    'acronyms' => [
        'MFA' => 'Multi-Factor Authentication',
        'PII' => 'Personally Identifiable Information',
        'PHI' => 'Protected Health Information',
        'GDPR' => 'General Data Protection Regulation',
        'HIPAA' => 'Health Insurance Portability and Accountability Act',
        'SIEM' => 'Security Information and Event Management',
        'DLP' => 'Data Loss Prevention',
        'IAM' => 'Identity and Access Management',
        'SSO' => 'Single Sign-On',
    ],

    /*
    |--------------------------------------------------------------------------
    | Action verbs
    |--------------------------------------------------------------------------
    */

    'action_verbs' => [
        'enable', 'review', 'protect', 'monitor', 'track', 'verify', 'remove',
        'update', 'approve', 'document', 'test', 'encrypt', 'respond', 'require',
        'limit', 'collect', 'store', 'classify', 'scan', 'patch', 'backup',
        'restore', 'train', 'disable', 'delete', 'retain', 'dispose', 'confirm',
        'assign', 'restrict', 'record', 'maintain', 'install', 'configure',
    ],

    /*
    |--------------------------------------------------------------------------
    | Practice categories
    |--------------------------------------------------------------------------
    */

    'categories' => [
        'protect-accounts' => 'Protect accounts',
        'protect-devices' => 'Protect devices',
        'protect-data' => 'Protect data',
        'protect-applications' => 'Protect applications',
        'use-ai-safely' => 'Use AI safely',
        'manage-access' => 'Manage access',
        'keep-systems-updated' => 'Keep systems updated',
        'detect-threats' => 'Detect threats',
        'respond-to-incidents' => 'Respond to incidents',
        'recover-from-disruptions' => 'Recover from disruptions',
        'manage-vendors' => 'Manage vendors',
        'govern-risk-and-compliance' => 'Govern risk and compliance',
        'train-people' => 'Train people',
    ],

];
