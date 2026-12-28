<?php

return [

    'title' => 'Security outcomes',
    'subtitle' => 'What is true about the estate right now. A missing source is shown as unknown, not as a clean zero.',
    'unknown' => 'Unknown',
    'stale' => 'Stale evidence',
    'as_of' => 'As of :time',
    'sources' => 'Sources',
    'supports' => 'Helps with',
    'technical' => 'Technical detail',
    'next' => 'What to do next',
    'no_source' => 'No source connected yet',

    'metrics' => [

        'assets.coverage' => [
            'label' => 'Asset coverage',
            'business' => ':covered of :total known systems are reporting.',
            'technical' => 'Fresh discovery coverage across the asset register.',
            'action' => 'Review missed assets',
        ],

        'patching.pending' => [
            'label' => 'Patch health',
            'business' => ':pending of :reporting reporting systems need security updates or a reboot.',
            'technical' => 'Hosts with a fresh PatchMon report and at least one pending security update or a required reboot.',
            'action' => 'Review patching gaps',
        ],

        'governance.policy_acceptance' => [
            'label' => 'Policy acceptance',
            'business' => ':percent% of required policy acceptances are current.',
            'technical' => 'Current-revision acknowledgements across active policies and active users.',
            'action' => 'Review policy coverage',
        ],

        'awareness.phishing_failure_rate' => [
            'label' => 'Phishing resilience',
            'business' => ':percent% of simulated recipients clicked a phishing link.',
            'technical' => 'Weighted click rate across completed Gophish campaigns in the last 365 days. A missing or partial campaign is excluded, not counted as zero.',
            'action' => 'Review awareness evidence',
        ],

    ],

    'source' => [
        'internal' => 'OpenGRC register',
        'wazuh' => 'Wazuh',
        'patchmon' => 'PatchMon',
        'discovery' => 'Discovery',
        'network_posture' => 'Network posture',
    ],

    'breakdown' => [
        'undocumented' => 'Undocumented',
        'stale' => 'Stale',
        'critical_gaps' => 'Critical gaps',
        'agentless' => 'Agentless',
        'reporting' => 'Reporting',
        'security_updates' => 'Security updates',
        'outdated_packages' => 'Outdated packages',
        'needs_reboot' => 'Need reboot',
        'critical_high_pending' => 'Critical/high pending',
        'policies' => 'Policies',
        'users' => 'People',
        'acknowledged' => 'Acknowledged',
        'outstanding' => 'Outstanding',
        'campaigns' => 'Campaigns',
        'sent' => 'Simulated recipients',
        'clicked' => 'Clicked',
        'submitted' => 'Submitted data',
    ],

];
