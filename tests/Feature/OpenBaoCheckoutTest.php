<?php

namespace Tests\Feature;

use App\Enums\NonHumanIdentityType;
use App\Enums\UserRole;
use App\Models\NonHumanIdentity;
use App\Models\OpenBaoAuditEvent;
use App\Models\SecretCheckout;
use App\Models\User;
use App\Services\Secrets\SecretCheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class OpenBaoCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'services.openbao.base_url' => 'https://openbao.test:8200',
            'services.openbao.checkout_token' => 'broker-token',
            'services.openbao.kv_mount' => 'secret',
            'services.openbao.timeout' => 5,
            'services.openbao.checkout_authorization_minutes' => 30,
            'services.openbao.checkout_max_ttl_minutes' => 15,
        ]);
    }

    #[Test]
    public function a_manual_checkout_requires_independent_admin_approval_and_yields_one_token(): void
    {
        $requester = User::factory()->create(['role' => UserRole::Editor]);
        $otherAdmin = User::factory()->create(['role' => UserRole::Admin]);
        $editorApprover = User::factory()->create(['role' => UserRole::Editor]);
        $identity = $this->identity('openbao://secret/opengrc/wazuh-api');

        $service = app(SecretCheckoutService::class);
        $checkout = $service->request($identity, $requester, 'Investigate a failed Wazuh connector run.', 5);

        $this->assertSame(SecretCheckout::STATUS_REQUESTED, $checkout->status);

        try {
            $service->approve($checkout, $requester);
            $this->fail('The requester must not approve their own checkout.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Separation of duties', $exception->getMessage());
        }

        try {
            $service->approve($checkout, $editorApprover);
            $this->fail('A non-admin must not approve a checkout.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('administrator', $exception->getMessage());
        }

        $service->approve($checkout, $otherAdmin);
        $this->assertSame(SecretCheckout::STATUS_APPROVED, $checkout->status);
        $this->assertSame($otherAdmin->getKey(), $checkout->approved_by);
        $this->assertNotNull($checkout->authorization_expires_at);

        $this->fakeOpenBao(token: 's.single-use-token', accessor: 'accessor-one');

        try {
            $service->claim($checkout, $otherAdmin);
            $this->fail('Another user must not claim the token.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('requester', $exception->getMessage());
        }

        $issued = $service->claim($checkout, $requester);

        $this->assertSame('s.single-use-token', $issued['token']);
        $checkout->refresh();
        $this->assertSame(SecretCheckout::STATUS_ISSUED, $checkout->status);
        $this->assertNotNull($checkout->openbao_policy_name);
        $this->assertSame('accessor-one', $checkout->openbao_accessor);
        $this->assertNotNull($checkout->token_expires_at);

        $this->assertStringNotContainsString('s.single-use-token', json_encode($checkout->getAttributes()) ?: '');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/v1/sys/policies/acl/checkout-')
            && str_contains((string) ($request['policy'] ?? ''), 'path "secret/data/opengrc/wazuh-api"')
            && $request->hasHeader('X-Vault-Token', 'broker-token'));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://openbao.test:8200/v1/auth/token/create/openbao-checkout'
            && ($request['num_uses'] ?? null) === 1
            && ($request['ttl'] ?? null) === '5m'
            && ($request['renewable'] ?? null) === false);

        try {
            $service->claim($checkout, $requester);
            $this->fail('An issued checkout must be single-use.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('approved', $exception->getMessage());
        }
    }

    #[Test]
    public function invalid_references_and_short_reasons_are_rejected(): void
    {
        $requester = User::factory()->create(['role' => UserRole::Editor]);
        $service = app(SecretCheckoutService::class);

        foreach ([
            'openbao://secret/other/wazuh-api',
            'vault://kv/opengrc/wazuh-api',
            'openbao://secret/opengrc/../escape',
            '',
        ] as $reference) {
            $identity = NonHumanIdentity::factory()->create([
                'system' => 'Wazuh',
                'name' => 'Wazuh '.md5($reference),
                'type' => NonHumanIdentityType::ApiToken,
                'secret_reference' => $reference,
            ]);

            try {
                $service->request($identity, $requester, 'A legitimate reason for checkout.');
                $this->fail("Expected rejection for reference: {$reference}");
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }

        $identity = $this->identity('openbao://secret/opengrc/wazuh-api');

        $this->expectException(InvalidArgumentException::class);
        $service->request($identity, $requester, 'short');
    }

    #[Test]
    public function an_unclaimed_authorization_and_an_issued_token_expire(): void
    {
        $requester = User::factory()->create(['role' => UserRole::Editor]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $identity = $this->identity('openbao://secret/opengrc/wazuh-api');
        $service = app(SecretCheckoutService::class);

        $unclaimed = $service->request($identity, $requester, 'Investigate a failed connector run.');
        $service->approve($unclaimed, $admin);

        $this->travel(31)->minutes();
        $service->expire();
        $this->assertSame(SecretCheckout::STATUS_EXPIRED, $unclaimed->refresh()->status);

        try {
            $service->claim($unclaimed, $requester);
            $this->fail('An expired authorization must not issue a token.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('approved', $exception->getMessage());
        }

        $this->travelBack();

        $claimed = $service->request($identity, $requester, 'Investigate a failed connector run again.');
        $service->approve($claimed, $admin);
        $this->fakeOpenBao();
        $service->claim($claimed, $requester);

        $this->travel(6)->minutes();
        $this->artisan('opengrc:openbao:checkouts:expire')->assertSuccessful();
        $this->assertSame(SecretCheckout::STATUS_EXPIRED, $claimed->refresh()->status);
    }

    #[Test]
    public function the_claim_api_only_returns_a_one_time_token_to_the_requester(): void
    {
        $requester = User::factory()->create(['role' => UserRole::Editor]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $identity = $this->identity('openbao://secret/opengrc/wazuh-api');
        $service = app(SecretCheckoutService::class);
        $checkout = $service->request($identity, $requester, 'Investigate a failed connector run.');
        $service->approve($checkout, $admin);
        $this->fakeOpenBao(token: 's.api-token');

        $otherToken = $admin->createToken('other-user')->plainTextToken;
        $response = $this->withToken($otherToken)
            ->postJson('/api/v1/secret-checkouts/'.$checkout->getKey().'/claim');

        $response->assertStatus(422)->assertJsonValidationErrors('checkout');

        $this->app['auth']->forgetGuards();

        $requesterToken = $requester->createToken('requester')->plainTextToken;
        $claimed = $this->withToken($requesterToken)
            ->postJson('/api/v1/secret-checkouts/'.$checkout->getKey().'/claim');

        $claimed->assertOk()
            ->assertJsonPath('token', 's.api-token')
            ->assertJsonPath('data_path', 'secret/data/opengrc/wazuh-api');

        $this->assertStringContainsString('no-store', (string) $claimed->headers->get('Cache-Control'));
        $this->assertDatabaseMissing('secret_checkouts', ['openbao_accessor' => 's.api-token']);
    }

    #[Test]
    public function audit_ingestion_requires_scope_checksum_and_classifies_actor(): void
    {
        $shipper = User::factory()->create(['role' => UserRole::Viewer]);
        $shipperToken = $shipper->createToken('openbao-audit', ['openbao.audit.write']);
        $shipperToken->accessToken->forceFill(['client_id' => 'openbao-audit'])->save();

        $requester = User::factory()->create(['role' => UserRole::Editor]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $identity = $this->identity('openbao://secret/opengrc/wazuh-api');
        $service = app(SecretCheckoutService::class);
        $checkout = $service->request($identity, $requester, 'Investigate a failed connector run.');
        $service->approve($checkout, $admin);
        $checkout->forceFill(['status' => SecretCheckout::STATUS_ISSUED, 'openbao_policy_name' => 'checkout-abc123'])->save();

        $events = [
            $this->auditEvent('req-service', 'secret/data/opengrc/wazuh-api', ['opengrc-evidence-secrets'], true),
            $this->auditEvent('req-checkout', 'secret/data/opengrc/wazuh-api', ['checkout-abc123'], true, 'checkout:'.$checkout->getKey()),
            $this->auditEvent('req-manual', 'secret/data/opengrc/npm-automation', ['default'], true, 'some-human-token'),
            $this->auditEvent('req-root', 'secret/data/opengrc/wazuh-api', ['root'], true, 'root'),
            $this->auditEvent('req-denied', 'secret/data/opengrc/forgejo-api', ['default'], false, 'some-human-token'),
        ];

        $payload = ['sha256' => $this->canonicalSha256($events), 'events' => $events];
        $token = $shipperToken->plainTextToken;

        $noScope = User::factory()->create()->createToken('viewer', ['evidence.write'])->plainTextToken;
        $this->withToken($noScope)->postJson('/api/v1/openbao/audit-events', $payload)->assertForbidden();

        $this->app['auth']->forgetGuards();

        $tampered = $payload;
        $tampered['events'][0]['path'] = 'secret/data/opengrc/forgejo-api';
        $this->withToken($token)->postJson('/api/v1/openbao/audit-events', $tampered)->assertStatus(422);
        $this->assertDatabaseCount('openbao_audit_events', 0);

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson('/api/v1/openbao/audit-events', $payload)
            ->assertStatus(202)
            ->assertJsonPath('accepted', 5)
            ->assertJsonPath('duplicates', 0);

        $this->assertDatabaseHas('openbao_audit_events', [
            'audit_request_id' => 'req-service',
            'actor_class' => OpenBaoAuditEvent::ACTOR_SERVICE,
        ]);
        $this->assertDatabaseHas('openbao_audit_events', [
            'audit_request_id' => 'req-checkout',
            'actor_class' => OpenBaoAuditEvent::ACTOR_MANUAL_AUTHORIZED,
            'secret_checkout_id' => $checkout->getKey(),
        ]);
        $this->assertDatabaseHas('openbao_audit_events', [
            'audit_request_id' => 'req-manual',
            'actor_class' => OpenBaoAuditEvent::ACTOR_MANUAL_UNAPPROVED,
        ]);
        $this->assertDatabaseHas('openbao_audit_events', [
            'audit_request_id' => 'req-root',
            'actor_class' => OpenBaoAuditEvent::ACTOR_BREAK_GLASS,
        ]);
        $this->assertDatabaseHas('openbao_audit_events', [
            'audit_request_id' => 'req-denied',
            'allowed' => false,
        ]);

        $row = OpenBaoAuditEvent::query()->where('audit_request_id', 'req-service')->sole();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $row->event_sha256);

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson('/api/v1/openbao/audit-events', $payload)
            ->assertStatus(202)
            ->assertJsonPath('accepted', 0)
            ->assertJsonPath('duplicates', 5);

        $this->app['auth']->forgetGuards();

        $badPath = $events;
        $badPath[0]['path'] = 'secret/metadata/opengrc/wazuh-api';
        $this->withToken($token)
            ->postJson('/api/v1/openbao/audit-events', [
                'sha256' => $this->canonicalSha256($badPath),
                'events' => $badPath,
            ])
            ->assertStatus(422);
    }

    private function identity(string $reference): NonHumanIdentity
    {
        return NonHumanIdentity::factory()->create([
            'name' => 'Wazuh API reader '.md5($reference),
            'system' => 'Wazuh',
            'type' => NonHumanIdentityType::ApiToken,
            'secret_reference' => $reference,
            'owner_id' => User::factory()->create(['role' => UserRole::Admin])->getKey(),
        ]);
    }

    private function fakeOpenBao(string $token = 's.one-time-token', string $accessor = 'accessor-1'): void
    {
        Http::fake([
            'https://openbao.test:8200/v1/sys/policies/acl/*' => Http::response('', 204),
            'https://openbao.test:8200/v1/auth/token/create/openbao-checkout' => Http::response([
                'auth' => [
                    'client_token' => $token,
                    'accessor' => $accessor,
                    'lease_duration' => 300,
                ],
            ]),
        ]);
    }

    /**
     * @param  array<int, string>  $policies
     * @return array<string, mixed>
     */
    private function auditEvent(
        string $id,
        string $path,
        array $policies,
        bool $allowed,
        ?string $displayName = null,
    ): array {
        return [
            'audit_request_id' => $id,
            'occurred_at' => '2026-12-30T01:02:03Z',
            'operation' => 'read',
            'path' => $path,
            'allowed' => $allowed,
            'token_display_name' => $displayName,
            'token_policies' => $policies,
            'token_accessor_hash' => 'hmac-sha256:abc',
            'remote_address' => '172.16.16.11',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $payload
     */
    private function canonicalSha256(array $payload): string
    {
        $sort = function (mixed &$value) use (&$sort): void {
            if (! is_array($value)) {
                return;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as &$child) {
                $sort($child);
            }
        };
        $sort($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
