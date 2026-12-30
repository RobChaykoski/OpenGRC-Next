<?php

/*
|--------------------------------------------------------------------------
| Command centre service registry
|--------------------------------------------------------------------------
|
| The registry is the allowlist for server-side health probes and the map of
| systems/services shown on the command centre. Health probes are unauthenticated
| GETs to health endpoints or auth boundaries; they never send credentials.
| admin_url is only rendered after the command centre policy allows it.
|
| owner_email is an ABAC attribute: an editor may open a service console only
| for a service they own, and destructive separation-of-duties checks refuse an
| owner acting on their own service. Inactive or unknown entries are ignored.
|
*/

return [
    'probe' => [
        'timeout' => 3,
        'connect_timeout' => 2,
        'stale_after_minutes' => 15,
    ],

    'services' => [
        'opengrc' => [
            'health_url' => 'https://opengrc.swocts.com/api/health',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://opengrc.swocts.com/app/estate',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Platform',
            'criticality' => 'critical',
            'category' => 'platform',
            'environment' => 'production',
            'api_target' => 'OpenGRC',
        ],
        'authentik' => [
            'health_url' => 'https://auth.swocts.com/application/o/opengrc/.well-known/openid-configuration',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://auth.swocts.com/if/admin/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Identity owner',
            'criticality' => 'critical',
            'category' => 'identity',
            'environment' => 'production',
            'api_target' => 'Authentik',
        ],
        'openbao' => [
            'health_url' => 'https://openbao.swocts.com:8200/v1/sys/health',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://openbao.swocts.com:8200/ui/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Secrets owner',
            'criticality' => 'critical',
            'category' => 'secrets',
            'environment' => 'production',
            'api_target' => 'OpenBao',
        ],
        'openmetadata' => [
            'health_url' => 'https://openmetadata.swocts.com/api/v1/system/version',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://openmetadata.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Data platform',
            'criticality' => 'high',
            'category' => 'data',
            'environment' => 'production',
            'api_target' => 'OpenMetadata',
        ],
        'wazuh' => [
            'health_url' => 'https://wazuh-api.swocts.com/',
            'expected_statuses' => [401],
            'verify_tls' => true,
            'admin_url' => 'https://wazuh-ui.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Platform',
            'criticality' => 'critical',
            'category' => 'endpoint',
            'environment' => 'production',
            'api_target' => 'Wazuh',
        ],
        'patchmon' => [
            'health_url' => 'https://patchmon.swocts.com/api/v1/api/hosts',
            'expected_statuses' => [401],
            'verify_tls' => true,
            'admin_url' => 'https://patchmon.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Platform',
            'criticality' => 'high',
            'category' => 'patching',
            'environment' => 'production',
            'api_target' => 'PatchMon',
        ],
        'fleet' => [
            'health_url' => 'https://fleet.swocts.com/healthz',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://fleet.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Endpoint management',
            'criticality' => 'high',
            'category' => 'endpoint',
            'environment' => 'production',
            'api_target' => 'Fleet MDM',
        ],
        'forgejo' => [
            'health_url' => 'https://git.swocts.com/api/healthz',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://git.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Platform',
            'criticality' => 'high',
            'category' => 'source-control',
            'environment' => 'production',
            'api_target' => 'Forgejo',
        ],
        'gophish' => [
            'health_url' => 'https://gophish.swocts.com/',
            'expected_statuses' => [302],
            'verify_tls' => true,
            'admin_url' => 'https://gophish.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Security awareness',
            'criticality' => 'high',
            'category' => 'awareness',
            'environment' => 'production',
            'api_target' => 'GoPhish',
        ],
        'opnsense' => [
            'health_url' => 'https://opnsense.swocts.com/',
            'expected_statuses' => [302],
            'verify_tls' => true,
            'admin_url' => 'https://opnsense.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Network owner',
            'criticality' => 'critical',
            'category' => 'network',
            'environment' => 'production',
            'api_target' => 'OPNsense',
        ],
        'nginx-proxy-manager' => [
            'health_url' => 'https://nginx-proxy-manager.swocts.com/api/',
            'expected_statuses' => [302],
            'verify_tls' => true,
            'admin_url' => 'https://nginx-proxy-manager.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Platform',
            'criticality' => 'critical',
            'category' => 'network',
            'environment' => 'production',
            'api_target' => 'Nginx Proxy Manager',
        ],
        'grafana' => [
            'health_url' => 'https://health.swocts.com/api/health',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://health.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Operations',
            'criticality' => 'high',
            'category' => 'monitoring',
            'environment' => 'production',
            'api_target' => 'Grafana',
        ],
        'scanopy' => [
            'health_url' => 'https://scanopy.swocts.com/api/health',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://scanopy.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Operations',
            'criticality' => 'medium',
            'category' => 'discovery',
            'environment' => 'production',
            'api_target' => 'Scanopy',
        ],
        'vaultwarden' => [
            'health_url' => 'https://vault.swocts.com/alive',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://vault.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Secrets owner',
            'criticality' => 'high',
            'category' => 'secrets',
            'environment' => 'production',
            'api_target' => 'Vaultwarden',
        ],
        'reporting' => [
            'health_url' => 'https://reporting.swocts.com/',
            'expected_statuses' => [303],
            'verify_tls' => true,
            'admin_url' => 'https://reporting.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Operations',
            'criticality' => 'medium',
            'category' => 'reporting',
            'environment' => 'production',
            'api_target' => 'Reporting',
        ],
        'homepage' => [
            'health_url' => 'https://homepage.swocts.com/',
            'expected_statuses' => [302],
            'verify_tls' => true,
            'admin_url' => 'https://homepage.swocts.com/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Operations',
            'criticality' => 'medium',
            'category' => 'portal',
            'environment' => 'production',
            'api_target' => 'Homepage',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Zero-trust assurance attributes
    |--------------------------------------------------------------------------
    |
    | identity: authentik (federated SSO), token (scoped machine/admin token),
    |           local (local account or break-glass login)
    | scoped_api: API requires an authenticated, least-privilege credential
    | secret_store: openbao, internal (platform-native vault/settings), external
    | transport: verified-tls, self-signed-internal, internal-http
    |
    | The command centre derives MFA, telemetry and ownership checks from the
    | policy, probe snapshot and registry so the assurance view stays live.
    |
    */
    'zero_trust' => [
        'opengrc' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'authentik' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'openbao' => ['identity' => 'token', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'openmetadata' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'wazuh' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'patchmon' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'fleet' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'forgejo' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'gophish' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'opnsense' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'nginx-proxy-manager' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'grafana' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'scanopy' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'vaultwarden' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'reporting' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'homepage' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
    ],
];
