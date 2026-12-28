<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Pages\ApiConversations;
use App\Filament\Pages\Estate;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\ApiConversationEvent;
use App\Models\User;
use App\Services\Connectivity\ApiConversationRecorder;
use Filament\Facades\Filament;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApiConversationMonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.api_conversations.capture_in_tests' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
        $this->withoutVite();
    }

    #[Test]
    public function outbound_api_calls_are_recorded_as_sanitised_metadata_only(): void
    {
        Http::fake([
            'https://wazuh.test:55000/*' => Http::response(['data' => ['affected_items' => []]]),
        ]);

        Http::withToken('super-secret-token')
            ->get('https://wazuh.test:55000/agents?token=query-secret');

        $event = ApiConversationEvent::query()->sole();

        $this->assertSame('outbound', $event->direction);
        $this->assertSame('OpenGRC', $event->source_app);
        $this->assertSame('Wazuh', $event->target_app);
        $this->assertSame('GET', $event->method);
        $this->assertSame('/agents', $event->path);
        $this->assertSame('wazuh.test:55000', $event->host);
        $this->assertSame(200, $event->status_code);
        $this->assertTrue($event->success);

        $serialised = json_encode($event->toArray());
        $this->assertStringNotContainsString('super-secret-token', $serialised);
        $this->assertStringNotContainsString('query-secret', $serialised);
    }

    #[Test]
    public function the_recorder_measures_latency_and_sanitises_request_metadata(): void
    {
        $request = new \Illuminate\Http\Client\Request(
            new Request('Get', 'https://172.16.16.26:3000/api/v1/api/hosts/123?api_secret=leak')
        );

        $recorder = app(ApiConversationRecorder::class);
        $recorder->requestSent($request);
        usleep(5000);
        $recorder->responseReceived($request, 204);

        $event = ApiConversationEvent::query()->sole();

        $this->assertSame('PatchMon', $event->target_app);
        $this->assertSame('GET', $event->method);
        $this->assertSame('/api/v1/api/hosts/{id}', $event->path);
        $this->assertSame(204, $event->status_code);
        $this->assertTrue($event->success);
        $this->assertNotNull($event->latency_ms);
        $this->assertGreaterThanOrEqual(0, $event->latency_ms);
    }

    #[Test]
    public function failed_outbound_connections_are_recorded_without_credentials_or_query_strings(): void
    {
        $request = new \Illuminate\Http\Client\Request(
            new Request('GET', 'https://patchmon.test/api/v1/api/hosts?api_secret=leak')
        );

        $recorder = app(ApiConversationRecorder::class);
        $recorder->requestSent($request);
        $recorder->connectionFailed($request, new ConnectionException(
            'Connection failed https://user:password@patchmon.test/api/v1/api/hosts?api_secret=leak'
        ));

        $event = ApiConversationEvent::query()->sole();

        $this->assertSame('outbound', $event->direction);
        $this->assertSame('PatchMon', $event->target_app);
        $this->assertSame('/api/v1/api/hosts', $event->path);
        $this->assertNull($event->status_code);
        $this->assertFalse($event->success);
        $this->assertSame('ConnectionException', $event->error_class);
        $this->assertStringNotContainsString('password', (string) $event->error_message);
        $this->assertStringNotContainsString('leak', (string) $event->error_message);
    }

    #[Test]
    public function inbound_api_requests_are_recorded_and_the_health_route_is_public(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJson(['status' => 'ok', 'service' => 'opengrc']);

        $event = ApiConversationEvent::query()->sole();

        $this->assertSame('inbound', $event->direction);
        $this->assertSame('api-client', $event->source_app);
        $this->assertSame('OpenGRC', $event->target_app);
        $this->assertSame('GET', $event->method);
        $this->assertSame('/api/health', $event->path);
        $this->assertSame(200, $event->status_code);
        $this->assertTrue($event->success);
    }

    #[Test]
    public function the_api_conversation_page_shows_connections_and_recent_metadata(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        ApiConversationEvent::create([
            'direction' => 'outbound',
            'source_app' => 'OpenGRC',
            'target_app' => 'OpenBao',
            'method' => 'GET',
            'path' => '/v1/secret/metadata/opengrc/wazuh-api',
            'host' => 'openbao.swocts.com:8200',
            'status_code' => 200,
            'latency_ms' => 12,
            'success' => true,
            'occurred_at' => now(),
            'created_at' => now(),
        ]);

        $this->actingAs($editor)
            ->get(ApiConversations::getUrl())
            ->assertOk()
            ->assertSee(__('pages.api_conversations.title'))
            ->assertSee('OpenBao')
            ->assertSee('/v1/secret/metadata/opengrc/wazuh-api')
            ->assertSee('bg-slate-900');
    }

    #[Test]
    public function old_api_conversation_metadata_is_pruned_but_recent_calls_remain(): void
    {
        $old = ApiConversationEvent::create([
            'direction' => 'outbound',
            'source_app' => 'OpenGRC',
            'target_app' => 'Wazuh',
            'method' => 'GET',
            'path' => '/agents',
            'success' => true,
            'occurred_at' => now()->subDays(45),
            'created_at' => now()->subDays(45),
        ]);

        $recent = ApiConversationEvent::create([
            'direction' => 'outbound',
            'source_app' => 'OpenGRC',
            'target_app' => 'Wazuh',
            'method' => 'GET',
            'path' => '/agents',
            'success' => true,
            'occurred_at' => now()->subDays(2),
            'created_at' => now()->subDays(2),
        ]);

        $this->artisan('opengrc:api-conversations:prune')
            ->assertSuccessful();

        $this->assertDatabaseMissing('api_conversation_events', ['id' => $old->id]);
        $this->assertDatabaseHas('api_conversation_events', ['id' => $recent->id]);
    }

    #[Test]
    public function the_estate_page_links_to_api_conversations(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->get(Estate::getUrl())
            ->assertOk()
            ->assertSee(ApiConversations::getUrl());
    }
}
