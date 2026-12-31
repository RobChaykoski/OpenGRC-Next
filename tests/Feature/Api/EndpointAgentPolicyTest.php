<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\EndpointPolicyBundle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EnrollsEndpointDevice;
use Tests\TestCase;

class EndpointAgentPolicyTest extends TestCase
{
    use EnrollsEndpointDevice, RefreshDatabase;

    #[Test]
    public function a_device_credential_receives_the_latest_signed_policy_bundle_with_etag(): void
    {
        EndpointPolicyBundle::create([
            'version' => 'v1',
            'payload_sha256' => str_repeat('a', 64),
            'envelope' => ['schema' => 'opengrc.policy-bundle/v1', 'payload' => 'e30=', 'signature' => 'c2ln'],
            'published_at' => Carbon::parse('2026-12-30T10:00:00Z'),
        ]);
        EndpointPolicyBundle::create([
            'version' => 'v2',
            'payload_sha256' => str_repeat('b', 64),
            'envelope' => ['schema' => 'opengrc.policy-bundle/v1', 'payload' => 'eyJ2ZXJzaW9uIjoidjIifQ==', 'signature' => 'c2ln'],
            'published_at' => Carbon::parse('2026-12-30T11:00:00Z'),
        ]);

        $token = $this->enrollTestDevice()['token'];

        $response = $this->withToken($token)
            ->getJson('/api/v1/agent/policy')
            ->assertOk()
            ->assertHeader('ETag', '"'.str_repeat('b', 64).'"')
            ->assertHeader('X-OpenGRC-Policy-Version', 'v2')
            ->assertJsonPath('schema', 'opengrc.policy-bundle/v1')
            ->assertJsonPath('payload', 'eyJ2ZXJzaW9uIjoidjIifQ==');

        $response->assertHeader('Cache-Control', 'no-store, private');

        $this->withToken($token)
            ->withHeader('If-None-Match', '"'.str_repeat('b', 64).'"')
            ->getJson('/api/v1/agent/policy')
            ->assertStatus(304)
            ->assertHeader('X-OpenGRC-Policy-Version', 'v2');
    }

    #[Test]
    public function policy_delivery_requires_a_device_credential_with_policy_scope(): void
    {
        EndpointPolicyBundle::create([
            'version' => 'v1',
            'payload_sha256' => str_repeat('a', 64),
            'envelope' => ['schema' => 'opengrc.policy-bundle/v1', 'payload' => 'e30=', 'signature' => 'c2ln'],
            'published_at' => Carbon::now(),
        ]);

        $this->getJson('/api/v1/agent/policy')->assertUnauthorized();

        $legacy = User::factory()->create(['role' => UserRole::Admin])->createToken('legacy', ['evidence.write']);
        $legacy->accessToken->forceFill(['client_id' => 'endpoint-test'])->save();
        $this->withToken($legacy->plainTextToken)
            ->getJson('/api/v1/agent/policy')
            ->assertUnauthorized();

        $withoutScope = $this->enrollTestDevice(abilities: [])['token'];
        $this->withToken($withoutScope)
            ->getJson('/api/v1/agent/policy')
            ->assertForbidden();
    }

    #[Test]
    public function it_returns_not_found_when_no_policy_has_been_published(): void
    {
        $token = $this->enrollTestDevice()['token'];

        $this->withToken($token)
            ->getJson('/api/v1/agent/policy')
            ->assertNotFound();
    }
}
