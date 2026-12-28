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
            'health_url' => 'http://172.16.16.88:8080/api/health',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => '/app/estate',
            'owner_email' => 'platform@swocts.com',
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
            'owner_email' => 'platform@swocts.com',
            'owner_label' => 'Data platform',
            'criticality' => 'high',
            'category' => 'data',
            'environment' => 'production',
            'api_target' => 'OpenMetadata',
        ],
        'wazuh' => [
            'health_url' => 'https://172.16.16.5:55000/',
            'expected_statuses' => [401],
            'verify_tls' => false,
            'admin_url' => 'https://wazuh.rccms.ca/',
            'owner_email' => 'platform@swocts.com',
            'owner_label' => 'Platform',
            'criticality' => 'critical',
            'category' => 'endpoint',
            'environment' => 'production',
            'api_target' => 'Wazuh',
        ],
        'patchmon' => [
            'health_url' => 'http://172.16.16.26:3000/api/v1/api/hosts',
            'expected_statuses' => [401],
            'verify_tls' => true,
            'admin_url' => 'http://172.16.16.26:3000/',
            'owner_email' => 'platform@swocts.com',
            'owner_label' => 'Platform',
            'criticality' => 'high',
            'category' => 'patching',
            'environment' => 'production',
            'api_target' => 'PatchMon',
        ],
        'forgejo' => [
            'health_url' => 'https://git.swocts.com/api/healthz',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'https://git.swocts.com/',
            'owner_email' => 'platform@swocts.com',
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
            'health_url' => 'https://172.16.16.16/',
            'expected_statuses' => [200],
            'verify_tls' => false,
            'admin_url' => 'https://172.16.16.16/',
            'owner_email' => 'rob@swocts.com',
            'owner_label' => 'Network owner',
            'criticality' => 'critical',
            'category' => 'network',
            'environment' => 'production',
            'api_target' => 'OPNsense',
        ],
        'nginx-proxy-manager' => [
            'health_url' => 'http://172.16.16.11:81/api/',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'http://172.16.16.11:81/',
            'owner_email' => 'platform@swocts.com',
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
            'owner_email' => 'platform@swocts.com',
            'owner_label' => 'Operations',
            'criticality' => 'high',
            'category' => 'monitoring',
            'environment' => 'production',
            'api_target' => 'Grafana',
        ],
        'scanopy' => [
            'health_url' => 'http://172.16.16.97:60072/api/health',
            'expected_statuses' => [200],
            'verify_tls' => true,
            'admin_url' => 'http://172.16.16.97:60072/',
            'owner_email' => 'platform@swocts.com',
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
            'health_url' => 'http://172.16.16.88:8092/',
            'expected_statuses' => [303],
            'verify_tls' => true,
            'admin_url' => 'http://172.16.16.88:8092/',
            'owner_email' => 'platform@swocts.com',
            'owner_label' => 'Operations',
            'criticality' => 'medium',
            'category' => 'reporting',
            'environment' => 'production',
            'api_target' => 'Reporting',
        ],
        'homepage' => [
            'health_url' => 'http://172.16.16.96:3000/',
            'expected_statuses' => [307],
            'verify_tls' => true,
            'admin_url' => 'http://172.16.16.96:3000/',
            'owner_email' => 'platform@swocts.com',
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
        'opengrc' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'internal-http'],
        'authentik' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'openbao' => ['identity' => 'token', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'openmetadata' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'wazuh' => ['identity' => 'local', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'self-signed-internal'],
        'patchmon' => ['identity' => 'local', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'internal-http'],
        'forgejo' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'external', 'transport' => 'verified-tls'],
        'gophish' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        'opnsense' => ['identity' => 'local', 'scoped_api' => true, 'secret_store' => 'external', 'transport' => 'self-signed-internal'],
        'nginx-proxy-manager' => ['identity' => 'local', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'internal-http'],
        'grafana' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'scanopy' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'internal-http'],
        'vaultwarden' => ['identity' => 'local', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'verified-tls'],
        'reporting' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'internal', 'transport' => 'internal-http'],
        'homepage' => ['identity' => 'local', 'scoped_api' => false, 'secret_store' => 'external', 'transport' => 'internal-http'],
    ],
];
