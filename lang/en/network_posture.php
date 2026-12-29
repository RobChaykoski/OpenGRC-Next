<?php

return [
    'navigation' => 'Network posture',
    'title' => 'Network posture',

    'intro' => [
        'title' => 'What the devices actually look like',
        'body' => 'One row per device from its latest network-posture capture. A missing fact is Unknown, not a pass. A failing check is the latest validation for that device and rule; a fixed device leaves the list.',
    ],

    'summary' => [
        'devices' => 'Devices reporting',
        'fresh' => 'Fresh captures',
        'stale' => 'Stale captures',
        'unreachable' => 'Unreachable',
        'failing_checks' => 'Failing checks',
        'failing_devices' => 'Devices with failures',
        'drifting' => 'Drifting devices',
        'unbaselined' => ':count without a baseline',
        'unreadable' => 'Unreadable collectors',
        'latest' => 'Latest capture',
    ],

    'table' => [
        'heading' => 'Devices',
        'description' => 'Latest capture per device, with firmware and collector state.',
        'device' => 'Device',
        'firmware' => 'Firmware',
        'captured' => 'Last capture',
        'collectors' => 'Collectors',
        'failing' => 'Failing checks',
        'baseline' => 'Baseline',
        'config_changed' => 'Config last changed',
        'empty' => 'No device has reported a network posture capture yet.',
    ],

    'failures' => [
        'heading' => 'Failing checks',
        'description' => 'Current failed validation per device and rule. A fixed device leaves this list.',
        'check' => 'Check',
        'control' => 'Control',
        'severity' => 'Severity',
        'devices' => 'Devices',
        'empty' => 'No check is currently failing.',
    ],

    'badges' => [
        'fresh' => 'Fresh',
        'stale' => 'Stale',
        'unreachable' => 'Unreachable',
        'unknown' => 'Unknown',
        'approved' => 'Approved',
        'drift' => 'Drift',
        'no_baseline' => 'No baseline',
    ],

    'collectors' => [
        'readable' => ':readable of :total readable',
        'none' => 'No collector status in the capture',
    ],

    'empty' => [
        'heading' => 'No network posture capture yet',
        'body' => 'Run the collector on a device and ingest the document. A device with no capture is unknown, not clean.',
        'commands' => 'Commands',
    ],

    'commands' => [
        'collect' => 'Collect',
        'ingest' => 'Ingest',
    ],

    'firmware' => [
        'heading' => 'OPNsense firmware status',
        'description' => 'Read-only firmware and update state collected through the OPNsense API. It is separate from the config.xml posture capture.',
        'version' => 'Version :version',
        'series' => 'Series :series',
        'upgrades' => 'Pending upgrade packages',
        'reboot' => 'Reboot required',
        'reboot_required' => 'Required',
        'no_reboot' => 'Not required',
        'connection' => 'Connection / repository',
        'os' => 'OS version',
        'last_check' => 'Firmware check: :time',
        'system_status' => 'System status',
        'system_ok' => 'OK',
        'system_attention' => 'Needs attention',
        'interfaces' => 'Interfaces: :up of :total up (:enabled enabled)',
        'partial' => 'Some optional status endpoints were not readable: :details',
        'memory' => 'Memory used: :percent%',
        'traffic' => 'Interface traffic: :received received / :sent sent packets · :errors errors',
        'routes' => 'Routes: :total (:default default)',
        'arp' => 'ARP entries: :total (:expired expired)',
    ],

    'links' => [
        'asset' => 'Asset',
    ],
];
