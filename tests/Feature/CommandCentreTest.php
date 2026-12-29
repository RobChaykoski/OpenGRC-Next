<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\Dashboard;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\CommandCentreAction;
use App\Models\DlpFinding;
use App\Models\DlpPolicy;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\ServiceStatusSnapshot;
use App\Models\User;
use App\Services\CommandCentre\CommandCentreAuthorizer;
use App\Services\CommandCentre\CommandCentreOverview;
use App\Services\CommandCentre\ServiceProbe;
use App\Services\Connectivity\ApiConversationRecorder;
use Filament\Facades\Filament;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CommandCentreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['command_centre.services' => $this->test_services()]);
        config(['command_centre.probe.stale_after_minutes' => 15]);
        config(['command_centre.zero_trust' => [
            'alpha' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
            'beta' => ['identity' => 'local', 'scoped_api' => true, 'secret_store' => 'external', 'transport' => 'internal-http'],
            'gamma' => ['identity' => 'authentik', 'scoped_api' => true, 'secret_store' => 'openbao', 'transport' => 'verified-tls'],
        ]]);

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
        $this->withoutVite();
    }

    #[Test]
    public function viewers_have_read_only_access_and_are_denied_operations(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer, 'email' => 'viewer@example.test']);
        $authorizer = app(CommandCentreAuthorizer::class);

        $this->assertTrue($authorizer->can($viewer, 'view'));
        $this->assertFalse($authorizer->can($viewer, 'probe_services'));
        $this->assertFalse($authorizer->can($viewer, 'run_validation'));
        $this->assertFalse($authorizer->can($viewer, 'open_admin_console', 'alpha'));
        $this->assertSame('viewer_read_only', $authorizer->decide($viewer, 'probe_services')->reason);
    }

    #[Test]
    public function editors_can_run_safe_probes_and_open_only_owned_service_consoles(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor, 'email' => 'owner@example.test']);
        $authorizer = app(CommandCentreAuthorizer::class);

        $this->assertTrue($authorizer->can($editor, 'probe_services'));
        $this->assertFalse($authorizer->can($editor, 'run_validation'));
        $this->assertSame('editor_safe_only', $authorizer->decide($editor, 'run_collection')->reason);
        $this->assertTrue($authorizer->can($editor, 'open_admin_console', 'alpha'));
        $this->assertFalse($authorizer->can($editor, 'open_admin_console', 'beta'));
        $this->assertSame('owner_required', $authorizer->decide($editor, 'open_admin_console', 'beta')->reason);
    }

    #[Test]
    public function administrative_actions_require_mfa_and_critical_consoles_are_locked_without_it(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'email' => 'admin@example.test']);
        $authorizer = app(CommandCentreAuthorizer::class);

        $this->assertSame('mfa_required', $authorizer->decide($admin, 'run_validation')->reason);
        $this->assertSame('mfa_required', $authorizer->decide($admin, 'sync_openbao')->reason);
        $this->assertSame('mfa_required', $authorizer->decide($admin, 'open_admin_console', 'beta')->reason);
        $this->assertSame(['mfa'], $authorizer->decide($admin, 'run_validation')->obligations);

        $this->enrolMfa($admin);
        $authorizer = app(CommandCentreAuthorizer::class);

        $this->assertTrue($authorizer->can($admin, 'run_validation'));
        $this->assertTrue($authorizer->can($admin, 'run_collection'));
        $this->assertTrue($authorizer->can($admin, 'sync_openbao'));
        $this->assertTrue($authorizer->can($admin, 'open_admin_console', 'beta'));
    }

    #[Test]
    public function separation_of_duties_prevents_an_owner_running_maintenance_on_their_own_service(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'email' => 'admin@example.test']);
        $this->enrolMfa($admin);
        $authorizer = app(CommandCentreAuthorizer::class);

        // beta is owned by admin@example.test; alpha is owned by owner@example.test.
        $this->assertSame('sod_owner', $authorizer->decide($admin, 'run_maintenance', 'beta')->reason);
        $this->assertTrue($authorizer->can($admin, 'run_maintenance', 'alpha'));
        $this->assertSame('sod_owner', $authorizer->decide($admin, 'destructive', 'beta')->reason);
        $this->assertSame('dual_control', $authorizer->decide($admin, 'destructive', 'alpha')->reason);
    }

    #[Test]
    public function service_probe_stores_healthy_degraded_and_down_snapshots(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
            new Response(401, ['Content-Type' => 'application/json'], '{"error":"unauthorized"}'),
            new ConnectException('Connection timed out https://fail.test?token=secret', new Request('GET', 'https://fail.test')),
        ]);

        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $probe = new ServiceProbe(app(ApiConversationRecorder::class), $client);
        $results = $probe->probeAll();

        $this->assertArrayHasKey('alpha', $results);
        $this->assertSame('healthy', $results['alpha']->status);
        $this->assertSame(200, $results['alpha']->http_status);
        $this->assertNotNull($results['alpha']->latency_ms);

        $this->assertSame('healthy', $results['beta']->status);
        $this->assertSame(401, $results['beta']->http_status);

        $this->assertSame('down', $results['gamma']->status);
        $this->assertNull($results['gamma']->http_status);
        $this->assertStringNotContainsString('secret', (string) $results['gamma']->error_message);

        $this->assertDatabaseCount('service_status_snapshots', 3);
    }

    #[Test]
    public function unexpected_service_statuses_are_classified_as_down_or_degraded(): void
    {
        $mock = new MockHandler([
            new Response(503, [], 'unavailable'),
            new Response(200, [], '{}'),
            new Response(418, [], 'teapot'),
        ]);
        $probe = new ServiceProbe(app(ApiConversationRecorder::class), new Client(['handler' => HandlerStack::create($mock)]));
        $results = $probe->probeAll();

        $this->assertSame('down', $results['alpha']->status);
        $this->assertSame(503, $results['alpha']->http_status);
        $this->assertNotEmpty($results['alpha']->error_message);

        // beta expects 401; a 200 response is reachable but unexpected.
        $this->assertSame('degraded', $results['beta']->status);
        $this->assertSame(418, $results['gamma']->http_status);
        $this->assertSame('degraded', $results['gamma']->status);
    }

    #[Test]
    public function the_dashboard_renders_the_command_centre_service_grid_catalog_and_policy(): void
    {
        config(['command_centre.services' => array_merge($this->test_services(), [
            'gamma' => [
                'health_url' => 'https://gamma.test/health',
                'expected_statuses' => [200],
                'verify_tls' => true,
                'admin_url' => 'https://gamma.test/',
                'owner_email' => 'platform@example.test',
                'owner_label' => 'Platform',
                'criticality' => 'critical',
                'category' => 'data',
                'environment' => 'production',
                'api_target' => 'Gamma',
            ],
        ])]);

        $editor = User::factory()->create(['role' => UserRole::Editor, 'email' => 'owner@example.test']);

        ServiceStatusSnapshot::create([
            'service_key' => 'alpha',
            'status' => 'healthy',
            'http_status' => 200,
            'latency_ms' => 12,
            'checked_at' => now(),
        ]);
        ServiceStatusSnapshot::create([
            'service_key' => 'beta',
            'status' => 'down',
            'http_status' => 503,
            'latency_ms' => 40,
            'error_message' => 'Service unavailable',
            'checked_at' => now(),
        ]);

        $source = EvidenceSource::create([
            'name' => 'OpenMetadata (production)',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => ['base_url' => 'https://catalog.example/api', 'token' => 'secret-token'],
        ]);
        $job = EvidenceJob::create(['source_id' => $source->getKey(), 'status' => EvidenceJobStatus::Completed]);

        foreach ([
            'openmetadata:catalog:Analytics PostgreSQL' => [
                'service' => ['name' => 'Analytics PostgreSQL', 'type' => 'postgres'],
                'tableCount' => 10,
                'columnCount' => 80,
                'ownedTableCount' => 7,
                'classifiedTableCount' => 5,
                'classificationTags' => ['PII.Sensitive' => 4],
                'mappedClassifications' => ['personal_information' => 4],
            ],
        ] as $externalId => $payload) {
            EvidenceRecord::create([
                'source_id' => $source->getKey(),
                'job_id' => $job->getKey(),
                'external_id' => $externalId,
                'evidence_type' => 'catalog-governance',
                'status' => ControlStatus::Failed,
                'collected_at' => now(),
                'payload' => ['source' => 'openmetadata'] + $payload,
                'payload_sha256' => hash('sha256', $externalId),
                'idempotency_key' => hash('sha256', $externalId.'-key'),
                'ingested_at' => now(),
            ]);
        }

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'job_id' => $job->getKey(),
            'external_id' => 'openmetadata:inventory',
            'evidence_type' => 'catalog-inventory',
            'status' => ControlStatus::Effective,
            'collected_at' => now(),
            'payload' => [
                'source' => 'openmetadata',
                'counts' => [
                    'databaseServices' => 1,
                    'databases' => 2,
                    'schemas' => 3,
                    'tables' => 10,
                    'columns' => 80,
                    'pipelines' => 1,
                    'dashboards' => 2,
                    'topics' => 0,
                    'mlModels' => 1,
                    'domains' => 0,
                    'glossaries' => 0,
                ],
                'services' => [['name' => 'Analytics PostgreSQL', 'serviceType' => 'Postgres']],
                'databases' => [['name' => 'analytics', 'service' => 'Analytics PostgreSQL']],
            ],
            'payload_sha256' => hash('sha256', 'inventory'),
            'idempotency_key' => hash('sha256', 'inventory-key'),
            'ingested_at' => now(),
        ]);

        $this->actingAs($editor)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(__('command_centre.title'))
            ->assertSee('Alpha')
            ->assertSee('Beta')
            ->assertSee('Analytics PostgreSQL')
            ->assertSee('OpenMetadata consolidation')
            ->assertSee('RBAC')
            ->assertSee('ABAC')
            ->assertSee('PBAC')
            ->assertSee(__('command_centre.zero_trust.title'))
            ->assertSee(__('command_centre.nav.zero_trust'))
            ->assertDontSee('secret-token');
    }

    #[Test]
    public function failed_catalog_data_quality_tests_enter_the_action_queue(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $source = EvidenceSource::create([
            'name' => 'OpenMetadata (production)',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => [],
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => 'openmetadata:inventory',
            'evidence_type' => 'catalog-inventory',
            'status' => ControlStatus::Effective,
            'collected_at' => now(),
            'payload' => [
                'source' => 'openmetadata',
                'counts' => ['tables' => 10, 'columns' => 50],
                'dataQuality' => ['total' => 5, 'success' => 3, 'failed' => 2, 'aborted' => 0, 'queued' => 0, 'other' => 0, 'passRate' => 60.0],
            ],
            'payload_sha256' => hash('sha256', 'quality-inventory'),
            'idempotency_key' => hash('sha256', 'quality-inventory-key'),
            'ingested_at' => now(),
        ]);

        $this->actingAs($editor)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(__('command_centre.queue.catalog_quality_failed', ['count' => 2]))
            ->assertSee(__('command_centre.queue.catalog_quality_failed_detail', ['tests' => 5, 'rate' => 60.0]));
    }

    #[Test]
    public function a_viewer_cannot_trigger_a_control_action_and_the_denial_is_audited(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        Livewire::actingAs($viewer)
            ->test(Dashboard::class)
            ->call('probeServices')
            ->assertNotified(__('command_centre.action_notifications.denied_title'));

        $action = CommandCentreAction::query()->sole();
        $this->assertSame('probe_services', $action->action);
        $this->assertSame('denied', $action->outcome);
    }

    #[Test]
    public function an_editor_can_probe_services_and_the_success_is_audited(): void
    {
        config(['command_centre.services' => []]);
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        Livewire::actingAs($editor)
            ->test(Dashboard::class)
            ->call('probeServices')
            ->assertNotified(__('command_centre.action_notifications.completed_title'));

        $action = CommandCentreAction::query()->sole();
        $this->assertSame('probe_services', $action->action);
        $this->assertSame('succeeded', $action->outcome);
    }

    #[Test]
    public function the_command_centre_shows_dlp_protections_detections_and_quality_as_aggregates(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        DlpPolicy::create([
            'code' => 'DP-TEST',
            'name' => 'Test DLP policy',
            'action' => 'alert',
            'is_active' => true,
            'owner_id' => $editor->getKey(),
            'review_due_at' => now()->addDays(30)->toDateString(),
        ]);

        foreach ([
            ['action' => 'blocked', 'severity' => 'critical', 'identifier_types' => ['payment_card'], 'match_types' => ['Payment card number']],
            ['action' => 'flagged', 'severity' => 'high', 'identifier_types' => ['secret_assignment'], 'match_types' => ['Secret assignment']],
        ] as $index => $finding) {
            DlpFinding::create($finding + [
                'source' => 'upload',
                'content_sha256' => hash('sha256', 'sensitive-content-'.$index),
            ]);
        }

        $this->actingAs($editor)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(__('command_centre.sections.dlp'))
            ->assertSee(__('command_centre.dlp.blocked'))
            ->assertSee(__('command_centre.dlp.flagged'))
            ->assertSee(__('command_centre.dlp.critical_high'))
            ->assertSee(__('command_centre.dlp.unreviewed'))
            ->assertSee(__('command_centre.dlp.privacy_note'))
            ->assertSee(__('command_centre.queue.dlp_review_detail'))
            ->assertDontSee('sensitive-content-0')
            ->assertDontSee('sensitive-content-1');
    }

    #[Test]
    public function zero_trust_assurance_reports_covered_services_and_dimension_gaps(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor, 'email' => 'owner@example.test']);

        foreach (['alpha', 'beta'] as $key) {
            ServiceStatusSnapshot::create([
                'service_key' => $key,
                'status' => 'healthy',
                'http_status' => 200,
                'latency_ms' => 10,
                'checked_at' => now(),
            ]);
        }

        $overview = app(CommandCentreOverview::class)->forUser($editor);
        $zeroTrust = $overview['zero_trust'];

        $this->assertNotNull($zeroTrust['score']);
        $this->assertSame(3, $zeroTrust['services_total']);
        $this->assertSame(1, $zeroTrust['fully_covered']);

        $alpha = $zeroTrust['by_service']['alpha'];
        $this->assertSame([], $alpha['missing']);
        $beta = $zeroTrust['by_service']['beta'];
        $this->assertContains('Federated identity or scoped token', $beta['missing']);
        $this->assertContains('Managed secret store', $beta['missing']);
        $this->assertContains('Verified TLS transport', $beta['missing']);

        $dimensions = collect($zeroTrust['dimensions'])->keyBy('key');
        $this->assertSame(2, $dimensions['identity']['passed']);
        $this->assertContains('Beta', $dimensions['identity']['gaps']);
        $this->assertSame(3, $dimensions['scoped_api']['passed']);
    }

    #[Test]
    public function the_api_conversation_recorder_is_a_singleton(): void
    {
        $this->assertSame(
            app(ApiConversationRecorder::class),
            app(ApiConversationRecorder::class),
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function test_services(): array
    {
        return [
            'alpha' => [
                'health_url' => 'https://alpha.test/health',
                'expected_statuses' => [200],
                'verify_tls' => true,
                'admin_url' => 'https://alpha.test/',
                'owner_email' => 'owner@example.test',
                'owner_label' => 'Owner',
                'criticality' => 'medium',
                'category' => 'platform',
                'environment' => 'production',
                'api_target' => 'Alpha',
            ],
            'beta' => [
                'health_url' => 'https://beta.test/health',
                'expected_statuses' => [401],
                'verify_tls' => true,
                'admin_url' => 'https://beta.test/',
                'owner_email' => 'admin@example.test',
                'owner_label' => 'Identity',
                'criticality' => 'critical',
                'category' => 'identity',
                'environment' => 'production',
                'api_target' => 'Beta',
            ],
            'gamma' => [
                'health_url' => 'https://gamma.test/health',
                'expected_statuses' => [200],
                'verify_tls' => true,
                'admin_url' => 'https://gamma.test/',
                'owner_email' => 'platform@example.test',
                'owner_label' => 'Platform',
                'criticality' => 'high',
                'category' => 'data',
                'environment' => 'production',
                'api_target' => 'Gamma',
            ],
        ];
    }

    private function enrolMfa(User $user): void
    {
        $user->breezySessions()->create([
            'two_factor_secret' => 'test-secret',
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
            'panel_id' => 'app',
        ]);

        $user->load('breezySession');
        $user->unsetRelation('breezySession');
    }
}
