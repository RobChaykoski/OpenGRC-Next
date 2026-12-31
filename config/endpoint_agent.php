<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Endpoint agent credentials
    |--------------------------------------------------------------------------
    |
    | Agent access tokens are opaque 256-bit random values, stored only as a
    | keyed HMAC-SHA-256 digest. Set ENDPOINT_AGENT_TOKEN_PEPPER to a secret
    | held outside the database (for example in OpenBao); when omitted the
    | application key is used as the server-side pepper.
    |
    */

    'algorithm' => 'hybrid-ed25519-mldsa65-v1',

    'access_token_ttl_hours' => (int) env('ENDPOINT_AGENT_TOKEN_TTL_HOURS', 24),

    'enrollment_token_ttl_minutes' => (int) env('ENDPOINT_AGENT_ENROLLMENT_TTL_MINUTES', 15),

    'renewal_nonce_ttl_minutes' => (int) env('ENDPOINT_AGENT_NONCE_TTL_MINUTES', 5),

    'token_pepper' => env('ENDPOINT_AGENT_TOKEN_PEPPER'),

    /*
    | Binary built from agent/cmd/opengrc-pqverify. Used when PHP's OpenSSL
    | does not provide ML-DSA-65 verification (for example OpenSSL 3.0).
    */
    'pq_verify_binary' => env('OPENGRC_PQ_VERIFY_BINARY', '/usr/local/bin/opengrc-pqverify'),

    'abilities' => [
        'evidence.write',
        'agent.policy.read',
        'agent.update.read',
        'agent.update.execute',
        'agent.update.result',
        'agent.credentials.renew',
    ],

    /*
    |--------------------------------------------------------------------------
    | Job-function authorization (RBAC + ABAC/PBAC)
    |--------------------------------------------------------------------------
    |
    | Base roles remain the coarse gate. Authentik groups are allowlisted here
    | and mapped to endpoint-specific capabilities; unknown groups are ignored.
    | Scoped groups require users.client_scope to include the resource client.
    |
    */

    'authorization' => [
        'role_capabilities' => [
            'admin' => ['*'],
            'editor' => [
                'endpoint.device.read',
                'endpoint.device.enroll',
                'endpoint.update.request',
                'endpoint.evidence.read',
            ],
            'viewer' => [
                'endpoint.device.read',
                'endpoint.evidence.read',
            ],
        ],

        'groups' => [
            'swocts-grc-admins' => ['*'],
            'swocts-grc-managers' => [
                'endpoint.device.read',
                'endpoint.update.request',
                'endpoint.evidence.read',
            ],
            'swocts-grc-auditors' => [
                'endpoint.device.read',
                'endpoint.evidence.read',
            ],
            'swocts-endpoint-operators' => [
                'endpoint.device.read',
                'endpoint.device.enroll',
                'endpoint.update.request',
            ],
            'swocts-change-approvers' => [
                'endpoint.device.read',
                'endpoint.device.revoke',
                'endpoint.update.approve',
                'endpoint.update.reject',
            ],
            'swocts-security-analysts' => [
                'endpoint.device.read',
                'endpoint.evidence.read',
            ],
            'swocts-privacy-officers' => [
                'endpoint.evidence.read',
            ],
            'swocts-service-owners' => [
                'endpoint.device.read',
                'endpoint.update.request',
            ],
            'swocts-break-glass' => ['*'],
        ],

        'scoped_groups' => ['swocts-service-owners'],

        // Privileged approvals require an MFA verification within this window.
        'mfa_freshness_minutes' => (int) env('ENDPOINT_MFA_FRESHNESS_MINUTES', 15),

        'fresh_mfa_abilities' => [
            'endpoint.update.approve',
            'endpoint.update.reject',
        ],

        'write_capabilities' => [
            'endpoint.device.enroll',
            'endpoint.device.revoke',
            'endpoint.update.request',
            'endpoint.update.approve',
            'endpoint.update.reject',
        ],
    ],
];
