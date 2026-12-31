<?php

namespace Tests\Feature\Endpoint;

use App\Enums\UserRole;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use App\Services\Endpoint\EndpointCredentialService;
use App\Services\Endpoint\MlDsa65Verifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EnrollsEndpointDevice;
use Tests\TestCase;

class EndpointDeviceCredentialTest extends TestCase
{
    use EnrollsEndpointDevice, RefreshDatabase;

    #[Test]
    public function an_admin_issues_a_one_time_enrollment_token_and_the_agent_enrolls_with_hybrid_keys(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $tokenResponse = $this->actingAs($admin)->postJson('/api/v1/endpoint-devices/enrollment-tokens', [
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'TEST-LAPTOP',
        ])->assertCreated()
            ->assertJsonPath('data.asset_identifier', 'test-laptop');

        $enrollmentToken = $tokenResponse->json('data.token');
        $this->assertStringStartsWith('ogr_enroll_', $enrollmentToken);
        $this->assertDatabaseMissing('endpoint_enrollment_tokens', ['token_hash' => $enrollmentToken]);
        $this->assertDatabaseHas('endpoint_enrollment_tokens', [
            'token_hash' => app(EndpointCredentialService::class)->hashToken($enrollmentToken),
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
        ]);

        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $edPublic = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        $mlPublic = random_bytes(1952);

        $enroll = $this->postJson('/api/v1/agent/enroll', [
            'enrollment_token' => $enrollmentToken,
            'asset_identifier' => 'test-laptop',
            'hostname' => 'TEST-LAPTOP',
            'os' => 'windows',
            'os_version' => '10.0.26100',
            'arch' => 'amd64',
            'alg' => config('endpoint_agent.algorithm'),
            'ed25519_public_key' => base64_encode($edPublic),
            'mldsa65_public_key' => base64_encode($mlPublic),
        ])->assertCreated()
            ->assertJsonPath('data.asset_identifier', 'test-laptop')
            ->assertJsonPath('data.alg', config('endpoint_agent.algorithm'));

        $token = $enroll->json('data.token');
        $this->assertStringStartsWith('ogr_agent_', $token);
        $this->assertStringContainsString('no-store', (string) $enroll->headers->get('Cache-Control'));
        $this->assertDatabaseMissing('endpoint_agent_credentials', ['token_hash' => $token]);
        $this->assertDatabaseHas('endpoint_agent_credentials', [
            'token_hash' => app(EndpointCredentialService::class)->hashToken($token),
        ]);
        $enroll->assertHeaderMissing('X-Powered-By');

        $this->postJson('/api/v1/agent/enroll', [
            'enrollment_token' => $enrollmentToken,
            'asset_identifier' => 'test-laptop',
            'alg' => config('endpoint_agent.algorithm'),
            'ed25519_public_key' => base64_encode($edPublic),
            'mldsa65_public_key' => base64_encode($mlPublic),
        ])->assertStatus(422);
    }

    #[Test]
    public function endpoint_device_denial_explains_the_missing_capability(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($viewer)->postJson('/api/v1/endpoint-devices/enrollment-tokens', [
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
        ])
            ->assertForbidden()
            ->assertJsonPath('ability', 'endpoint.device.enroll')
            ->assertJsonPath('message', 'Your account does not have the required capability (endpoint.device.enroll). Ask an administrator to grant it or the matching job-function group.');
    }

    #[Test]
    public function enrollment_fails_closed_for_expired_wrong_bound_or_invalid_key_requests(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $service = app(EndpointCredentialService::class);
        $issued = $service->issueEnrollmentToken($admin, 'endpoint-test', 'test-laptop');
        $issued['token']->forceFill(['expires_at' => Carbon::now()->subMinute()])->save();

        $this->postJson('/api/v1/agent/enroll', [
            'enrollment_token' => $issued['plain'],
            'asset_identifier' => 'test-laptop',
            'alg' => config('endpoint_agent.algorithm'),
            'ed25519_public_key' => base64_encode(random_bytes(32)),
            'mldsa65_public_key' => base64_encode(random_bytes(1952)),
        ])->assertStatus(422);

        $fresh = $service->issueEnrollmentToken($admin, 'endpoint-test', 'test-laptop');
        $this->postJson('/api/v1/agent/enroll', [
            'enrollment_token' => $fresh['plain'],
            'asset_identifier' => 'other-laptop',
            'alg' => config('endpoint_agent.algorithm'),
            'ed25519_public_key' => base64_encode(random_bytes(32)),
            'mldsa65_public_key' => base64_encode(random_bytes(1952)),
        ])->assertStatus(422);

        $this->postJson('/api/v1/agent/enroll', [
            'enrollment_token' => $fresh['plain'],
            'asset_identifier' => 'test-laptop',
            'alg' => config('endpoint_agent.algorithm'),
            'ed25519_public_key' => base64_encode(random_bytes(31)),
            'mldsa65_public_key' => base64_encode(random_bytes(1952)),
        ])->assertStatus(422);
    }

    #[Test]
    public function a_device_credential_is_device_scoped_and_only_accepts_its_own_evidence_asset(): void
    {
        $enrolled = $this->enrollTestDevice();
        $headers = ['Authorization' => 'Bearer '.$enrolled['token']];

        $evidence = [
            'schema' => 'opengrc.software-inventory/v1',
            'generatedAt' => '2026-12-31T00:00:00Z',
            'verdict' => 'passed',
            'host' => ['hostname' => 'test-laptop', 'os' => 'windows', 'osVersion' => '10.0.26100', 'arch' => 'amd64'],
            'inventory' => ['collectionStatus' => 'ok', 'softwareCount' => 1, 'truncated' => false, 'software' => [['name' => '7-Zip', 'version' => '24.08', 'publisher' => 'Igor Pavlov', 'source' => 'windows-uninstall']]],
            'errors' => [],
        ];
        $digest = $this->digest($evidence);

        $this->postJson('/api/v1/agent/evidence', [
            'id' => 'endpoint-inventory:test-laptop',
            'sha256' => $digest,
            'evidenceType' => 'software-inventory',
            'capturedAt' => '2026-12-31T00:00:00Z',
            'assetIdentifier' => 'test-laptop',
            'evidence' => $evidence,
        ], $headers)->assertCreated();

        $this->assertDatabaseHas('evidence_records', [
            'client_id' => 'endpoint-test',
            'external_id' => 'endpoint-inventory:test-laptop',
            'evidence_type' => 'software-inventory',
        ]);

        $this->postJson('/api/v1/agent/evidence', [
            'id' => 'endpoint-inventory:other',
            'sha256' => $digest,
            'evidenceType' => 'software-inventory',
            'capturedAt' => '2026-12-31T00:00:00Z',
            'assetIdentifier' => 'other-laptop',
            'evidence' => $evidence,
        ], $headers)->assertForbidden();

        $this->postJson('/api/v1/agent/evidence', [
            'id' => 'endpoint-dlp:test-laptop',
            'sha256' => $digest,
            'evidenceType' => 'endpoint-dlp',
            'capturedAt' => '2026-12-31T00:00:00Z',
            'assetIdentifier' => 'test-laptop',
            'evidence' => $evidence,
        ], $headers)->assertForbidden();
    }

    #[Test]
    public function agent_routes_reject_legacy_sanctum_tokens_and_missing_scopes(): void
    {
        $this->getJson('/api/v1/agent/policy')->assertUnauthorized();

        $legacy = User::factory()->create()->createToken('legacy', ['evidence.write']);
        $legacy->accessToken->forceFill(['client_id' => 'endpoint-test'])->save();
        $this->withToken($legacy->plainTextToken)
            ->getJson('/api/v1/agent/policy')
            ->assertUnauthorized();

        $enrolled = $this->enrollTestDevice(abilities: ['evidence.write']);
        $this->withToken($enrolled['token'])
            ->getJson('/api/v1/agent/policy')
            ->assertForbidden();
    }

    #[Test]
    public function a_device_can_renew_with_both_signatures_and_the_old_token_is_revoked(): void
    {
        $this->app->instance(MlDsa65Verifier::class, new class extends MlDsa65Verifier
        {
            public function verify(string $publicKeyBase64, string $message, string $signatureBase64): bool
            {
                return base64_decode($signatureBase64, true) === str_repeat("\x01", 3309);
            }
        });

        $enrolled = $this->enrollTestDevice();
        $token = $enrolled['token'];
        $headers = ['Authorization' => 'Bearer '.$token];

        $challenge = $this->postJson('/api/v1/agent/credentials/challenge', [], $headers)
            ->assertOk()
            ->assertJsonPath('data.device_id', $enrolled['device']->id);

        $nonce = (string) $challenge->json('data.nonce');
        $message = EndpointCredentialService::renewalMessage((int) $enrolled['device']->id, $nonce);
        $edSig = sodium_crypto_sign_detached($message, $enrolled['ed25519_secret']);
        $mlSig = str_repeat("\x01", 3309);

        $renew = $this->postJson('/api/v1/agent/credentials/renew', [
            'nonce' => $nonce,
            'ed25519_signature' => base64_encode($edSig),
            'mldsa65_signature' => base64_encode($mlSig),
        ], $headers)->assertOk()
            ->assertJsonPath('data.device_id', $enrolled['device']->id);

        $newToken = (string) $renew->json('data.token');
        $this->assertNotSame($token, $newToken);
        $this->assertStringStartsWith('ogr_agent_', $newToken);

        $this->withToken($token)->getJson('/api/v1/agent/policy')->assertUnauthorized();
        $this->withToken($newToken)->getJson('/api/v1/agent/policy')->assertNotFound();

        $this->assertDatabaseMissing('endpoint_agent_credentials', [
            'id' => $enrolled['credential']->id,
            'revoked_at' => null,
        ]);
    }

    #[Test]
    public function renewal_rejects_bad_signatures_replayed_nonces_and_revoked_devices(): void
    {
        $this->app->instance(MlDsa65Verifier::class, new class extends MlDsa65Verifier
        {
            public function verify(string $publicKeyBase64, string $message, string $signatureBase64): bool
            {
                return base64_decode($signatureBase64, true) === str_repeat("\x01", 3309);
            }
        });

        $enrolled = $this->enrollTestDevice();
        $headers = ['Authorization' => 'Bearer '.$enrolled['token']];
        $nonce = (string) $this->postJson('/api/v1/agent/credentials/challenge', [], $headers)->json('data.nonce');
        $message = EndpointCredentialService::renewalMessage((int) $enrolled['device']->id, $nonce);
        $edSig = sodium_crypto_sign_detached($message, $enrolled['ed25519_secret']);
        $mlSig = base64_encode(str_repeat("\x01", 3309));

        $this->postJson('/api/v1/agent/credentials/renew', [
            'nonce' => $nonce,
            'ed25519_signature' => base64_encode(str_repeat("\x02", 64)),
            'mldsa65_signature' => $mlSig,
        ], $headers)->assertStatus(401);

        $this->withToken($enrolled['token'])->getJson('/api/v1/agent/policy')->assertNotFound();

        $renewed = $this->postJson('/api/v1/agent/credentials/renew', [
            'nonce' => $nonce,
            'ed25519_signature' => base64_encode($edSig),
            'mldsa65_signature' => $mlSig,
        ], $headers)->assertOk();
        $newToken = (string) $renewed->json('data.token');

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)
            ->postJson('/api/v1/endpoint-devices/'.$enrolled['device']->id.'/revoke', ['reason' => 'stolen laptop'])
            ->assertOk()
            ->assertJsonPath('data.status', 'revoked');

        $this->withToken($newToken)->getJson('/api/v1/agent/policy')->assertUnauthorized();
        $this->postJson('/api/v1/agent/credentials/challenge', [], ['Authorization' => 'Bearer '.$newToken])
            ->assertUnauthorized();
    }

    #[Test]
    public function re_enrollment_replaces_the_device_and_revokes_its_old_credentials(): void
    {
        $first = $this->enrollTestDevice();
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $tokenResponse = $this->actingAs($admin)->postJson('/api/v1/endpoint-devices/enrollment-tokens', [
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
        ])->assertCreated();

        $enroll = $this->postJson('/api/v1/agent/enroll', [
            'enrollment_token' => $tokenResponse->json('data.token'),
            'asset_identifier' => 'test-laptop',
            'alg' => config('endpoint_agent.algorithm'),
            'ed25519_public_key' => base64_encode(random_bytes(32)),
            'mldsa65_public_key' => base64_encode(random_bytes(1952)),
        ])->assertCreated();

        $secondToken = (string) $enroll->json('data.token');
        $this->assertNotSame($first['device']->id, $enroll->json('data.device_id'));

        $this->withToken($first['token'])->getJson('/api/v1/agent/policy')->assertUnauthorized();
        $this->withToken($secondToken)->getJson('/api/v1/agent/policy')->assertNotFound();
        $this->assertDatabaseHas('endpoint_devices', [
            'id' => $first['device']->id,
            'status' => 'revoked',
            'revoke_reason' => 'replaced by re-enrollment',
        ]);
        $this->assertDatabaseMissing('endpoint_agent_credentials', [
            'id' => $first['credential']->id,
            'revoked_at' => null,
        ]);
    }

    #[Test]
    public function revocation_cancels_open_update_jobs_and_requires_a_reason(): void
    {
        $enrolled = $this->enrollTestDevice();
        $job = EndpointUpdateJob::create([
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
            'kind' => 'winget',
            'identifiers' => ['7zip.7zip'],
            'status' => EndpointUpdateJob::STATUS_APPROVED,
            'reason' => 'test',
            'requested_at' => now(),
        ]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)
            ->postJson('/api/v1/endpoint-devices/'.$enrolled['device']->id.'/revoke', [])
            ->assertUnprocessable();

        $this->actingAs($admin)
            ->postJson('/api/v1/endpoint-devices/'.$enrolled['device']->id.'/revoke', ['reason' => 'lost device'])
            ->assertOk();

        $this->assertDatabaseHas('endpoint_update_jobs', [
            'id' => $job->id,
            'status' => EndpointUpdateJob::STATUS_CANCELLED,
        ]);
        $this->assertDatabaseHas('endpoint_devices', [
            'id' => $enrolled['device']->id,
            'status' => 'revoked',
            'revoke_reason' => 'lost device',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function digest(array $payload): string
    {
        $this->sortKeys($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sortKeys(array &$payload): void
    {
        ksort($payload);
        foreach ($payload as &$value) {
            if (is_array($value)) {
                $this->sortKeys($value);
            }
        }
    }
}
