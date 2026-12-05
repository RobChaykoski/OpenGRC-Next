<?php

/**
 * Network posture rule packs.
 *
 * A pack is a reviewed mapping from normalised device facts to a published
 * control. The collector extracts facts; OpenGRC evaluates the assertions and
 * writes one ControlValidation per device per check, so a failing device is a
 * finding rather than a note in a report.
 *
 * Provenance rules:
 *  - DISA STIGs and vendor hardening guidance are public domain or published
 *    for use. CIS Benchmarks are licensed; do not paste their check text here.
 *    An operator who holds a CIS licence can add a local pack in their own
 *    installation without redistributing it.
 *  - `control` must match an imported identifier exactly, including punctuation.
 *  - A change to a published check is a new pack `version`; the import command
 *    disables the old rule and creates a new version instead of editing history.
 *
 * See docs/integrations/network-posture.md and ADR 0064.
 */
return [

    'default_pack' => 'stig-opnsense',

    'evidence_type' => 'network-posture',

    /*
    |--------------------------------------------------------------------------
    | Scheduled directory ingest
    |--------------------------------------------------------------------------
    |
    | A collector on the device writes one JSON document; the operator drops it
    | in `incoming`. The scheduled command ingests it, then moves the file to
    | `processed` or `failed`. The directory is under the private storage disk,
    | not the public one, and the command refuses symlinks and oversized files.
    |
    */
    'ingest' => [
        'incoming_path' => env('NETWORK_POSTURE_INCOMING_PATH', storage_path('app/network-posture/incoming')),
        'processed_path' => env('NETWORK_POSTURE_PROCESSED_PATH', storage_path('app/network-posture/processed')),
        'failed_path' => env('NETWORK_POSTURE_FAILED_PATH', storage_path('app/network-posture/failed')),
        'limit' => 100,
        'max_bytes' => 10 * 1024 * 1024,
    ],

    'packs' => [

        'stig-opnsense' => [
            'name' => 'OPNsense hardening baseline (STIG-aligned)',
            'version' => 1,
            'standard' => 'NIST-800-53r5',
            // The pack's primary outcome for reporting. Coverage follows the
            // reviewed control-to-outcome links in
            // config/canonical_control_links.php, so a logging or boundary
            // check can also support CTRL-NET-001 or CTRL-NET-004.
            'outcome' => 'CTRL-NET-002',
            'provenance' => 'DISA STIG and OPNsense hardening guidance; public-domain check intent, rewritten as fact assertions.',
            'checks' => [

                [
                    'id' => 'NET-MGMT-001',
                    'title' => 'Telnet management is disabled',
                    'control' => 'CM-6',
                    'severity' => 'high',
                    'assert' => [
                        ['path' => 'facts.management.telnetEnabled', 'op' => 'eq', 'value' => false],
                    ],
                ],

                [
                    'id' => 'NET-MGMT-002',
                    'title' => 'The administrative web interface uses HTTPS',
                    'control' => 'SC-8',
                    'severity' => 'high',
                    'assert' => [
                        ['path' => 'facts.management.webGuiHttps', 'op' => 'eq', 'value' => true],
                    ],
                ],

                [
                    'id' => 'NET-MGMT-003',
                    'title' => 'SSH remote administration uses protocol version 2',
                    'control' => 'AC-17',
                    'severity' => 'medium',
                    'assert' => [
                        ['path' => 'facts.management.sshEnabled', 'op' => 'eq', 'value' => true],
                        ['path' => 'facts.management.sshVersion', 'op' => 'eq', 'value' => 2],
                    ],
                ],

                [
                    'id' => 'NET-AUTH-001',
                    'title' => 'The root account is protected by a password',
                    'control' => 'IA-5',
                    'severity' => 'critical',
                    'assert' => [
                        ['path' => 'facts.aaa.rootPasswordSet', 'op' => 'eq', 'value' => true],
                    ],
                ],

                [
                    'id' => 'NET-AUTH-003',
                    'title' => 'Idle administrative sessions time out within 15 minutes',
                    'control' => 'AC-17',
                    'severity' => 'medium',
                    'assert' => [
                        ['path' => 'facts.hardening.idleTimeoutMinutes', 'op' => 'lte', 'value' => 15],
                    ],
                ],

                [
                    'id' => 'NET-AUTH-004',
                    'title' => 'Multi-factor authentication is enabled for administrators',
                    'control' => 'IA-2',
                    'severity' => 'high',
                    'assert' => [
                        ['path' => 'facts.aaa.mfaEnabled', 'op' => 'eq', 'value' => true],
                    ],
                ],

                [
                    'id' => 'NET-LOG-001',
                    'title' => 'Remote syslog is configured',
                    'control' => 'AU-2',
                    'severity' => 'high',
                    'assert' => [
                        ['path' => 'facts.logging.remoteSyslog', 'op' => 'eq', 'value' => true],
                    ],
                ],

                [
                    'id' => 'NET-LOG-002',
                    'title' => 'The device clock is synchronised by NTP',
                    'control' => 'AU-8',
                    'severity' => 'medium',
                    'assert' => [
                        ['path' => 'facts.logging.ntpEnabled', 'op' => 'eq', 'value' => true],
                    ],
                ],

                [
                    'id' => 'NET-TIME-001',
                    'title' => 'At least one NTP server is configured',
                    'control' => 'AU-8',
                    'severity' => 'medium',
                    'assert' => [
                        ['path' => 'facts.logging.ntpServerCount', 'op' => 'gte', 'value' => 1],
                    ],
                ],

                [
                    'id' => 'NET-POL-001',
                    'title' => 'No unrestricted any-to-any pass rule is enabled',
                    'control' => 'SC-7',
                    'severity' => 'critical',
                    'assert' => [
                        ['path' => 'facts.policy.anyAnyPassRules', 'op' => 'eq', 'value' => 0],
                    ],
                ],

                [
                    'id' => 'NET-POL-002',
                    'title' => 'The firewall has at least one enabled rule',
                    'control' => 'SC-7',
                    'severity' => 'medium',
                    'assert' => [
                        ['path' => 'facts.policy.ruleCount', 'op' => 'gte', 'value' => 1],
                    ],
                ],

                [
                    'id' => 'NET-CFG-001',
                    'title' => 'Configuration matches the approved baseline',
                    'control' => 'CM-3',
                    'severity' => 'high',
                    'baseline' => true,
                    'assert' => [
                        ['path' => 'config.drift', 'op' => 'eq', 'value' => false],
                    ],
                ],

                [
                    'id' => 'NET-FW-001',
                    'title' => 'The running firmware is supported',
                    'control' => 'SI-2',
                    'severity' => 'high',
                    'assert' => [
                        ['path' => 'facts.firmware.endOfSupport', 'op' => 'eq', 'value' => false],
                    ],
                ],

                [
                    'id' => 'NET-FW-002',
                    'title' => 'The running firmware is the approved version',
                    'control' => 'SI-2',
                    'severity' => 'high',
                    'assert' => [
                        ['path' => 'facts.firmware.current', 'op' => 'eq', 'value' => true],
                    ],
                ],

            ],
        ],

    ],

];
