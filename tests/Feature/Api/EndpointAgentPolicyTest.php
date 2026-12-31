<?php

namespace Tests\Feature\Api;

use App\Models\EndpointPolicyBundle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EndpointAgentPolicyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_agent_token_receives_the_latest_signed_policy_bundle_with_etag(): void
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

        $response = $this->withToken($this->token())
            ->getJson('/api/v1/agent/policy')
            ->assertOk()
            ->assertHeader('ETag', '"'.str_repeat('b', 64).'"')
            ->assertHeader('X-OpenGRC-Policy-Version', 'v2')
            ->assertJsonPath('schema', 'opengrc.policy-bundle/v1')
            ->assertJsonPath('payload', 'eyJ2ZXJzaW9uIjoidjIifQ==');

        $response->assertHeader('Cache-Control', 'no-store, private');

        $this->withToken($this->token())
            ->withHeader('If-None-Match', '"'.str_repeat('b', 64).'"')
            ->getJson('/api/v1/agent/policy')
            ->assertStatus(304)
            ->assertHeader('X-OpenGRC-Policy-Version', 'v2');
    }

    #[Test]
    public function policy_delivery_requires_a_scoped_client_token(): void
    {
        EndpointPolicyBundle::create([
            'version' => 'v1',
            'payload_sha256' => str_repeat('a', 64),
            'envelope' => ['schema' => 'opengrc.policy-bundle/v1', 'payload' => 'e30=', 'signature' => 'c2ln'],
            'published_at' => Carbon::now(),
        ]);

        $this->getJson('/api/v1/agent/policy')->assertUnauthorized();

        $this->withToken($this->token(abilities: []))
            ->getJson('/api/v1/agent/policy')
            ->assertForbidden();

        $this->withToken($this->token(clientId: null))
            ->getJson('/api/v1/agent/policy')
            ->assertForbidden();
    }

    #[Test]
    public function it_returns_not_found_when_no_policy_has_been_published(): void
    {
        $this->withToken($this->token())
            ->getJson('/api/v1/agent/policy')
            ->assertNotFound();
    }

    /**
     * @param  array<int, string>  $abilities
     */
    private function token(array $abilities = ['evidence.write'], ?string $clientId = 'sw octs'): string
    {
        $new = User::factory()->create()->createToken('endpoint-agent', $abilities);

        if ($clientId !== null) {
            $new->accessToken->forceFill(['client_id' => $clientId])->save();
        }

        return $new->plainTextToken;
    }
}
