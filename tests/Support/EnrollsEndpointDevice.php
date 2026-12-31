<?php

namespace Tests\Support;

use App\Enums\UserRole;
use App\Models\EndpointAgentCredential;
use App\Models\EndpointDevice;
use App\Models\User;
use App\Services\Endpoint\EndpointCredentialService;

trait EnrollsEndpointDevice
{
    /**
     * @param  array<int, string>|null  $abilities
     * @return array{token: string, device: EndpointDevice, credential: EndpointAgentCredential, ed25519_secret: string, ed25519_public: string, mldsa65_public: string}
     */
    protected function enrollTestDevice(
        string $clientId = 'endpoint-test',
        string $asset = 'test-laptop',
        ?array $abilities = null,
    ): array {
        $actor = User::factory()->create(['role' => UserRole::Admin]);
        $service = app(EndpointCredentialService::class);
        $issued = $service->issueEnrollmentToken($actor, $clientId, $asset);

        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $keypair = sodium_crypto_sign_seed_keypair($seed);
        $edPublic = sodium_crypto_sign_publickey($keypair);
        $edSecret = sodium_crypto_sign_secretkey($keypair);
        $mlPublic = random_bytes(1952);

        $enrolled = $service->enroll($issued['plain'], $asset, [
            'hostname' => strtoupper($asset),
            'os' => 'windows',
            'os_version' => '10.0.26100',
            'arch' => 'amd64',
            'alg' => (string) config('endpoint_agent.algorithm'),
            'ed25519_public_key' => base64_encode($edPublic),
            'mldsa65_public_key' => base64_encode($mlPublic),
        ]);

        if ($abilities !== null) {
            $enrolled['credential']->forceFill(['abilities' => $abilities])->save();
        }

        return [
            'token' => $enrolled['plain'],
            'device' => $enrolled['device'],
            'credential' => $enrolled['credential'],
            'ed25519_secret' => $edSecret,
            'ed25519_public' => $edPublic,
            'mldsa65_public' => $mlPublic,
        ];
    }
}
