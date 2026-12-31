<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EnrollsEndpointDevice;
use Tests\TestCase;

class EndpointUpdateJobTest extends TestCase
{
    use EnrollsEndpointDevice, RefreshDatabase;

    #[Test]
    public function an_editor_can_request_an_update_job_and_a_different_admin_can_approve_it(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $admin = User::factory()->create(['role' => UserRole::Admin, 'mfa_verified_at' => now()]);

        $response = $this->actingAs($editor)
            ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', EndpointUpdateJob::STATUS_PENDING_APPROVAL);

        $jobId = $response->json('data.id');

        $this->actingAs($editor)
            ->postJson("/api/v1/endpoint-update-jobs/{$jobId}/approve")
            ->assertForbidden();

        $this->actingAs($admin)
            ->postJson("/api/v1/endpoint-update-jobs/{$jobId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', EndpointUpdateJob::STATUS_APPROVED);

        $job = EndpointUpdateJob::query()->findOrFail($jobId);
        $this->assertSame($editor->id, $job->requested_by);
        $this->assertSame($admin->id, $job->decided_by);
        $this->assertNotNull($job->decided_at);
    }

    #[Test]
    public function an_admin_cannot_approve_their_own_request_and_viewers_cannot_request(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'mfa_verified_at' => now()]);
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($viewer)
            ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload())
            ->assertForbidden();

        $response = $this->actingAs($admin)
            ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload())
            ->assertCreated();

        $this->actingAs($admin)
            ->postJson('/api/v1/endpoint-update-jobs/'.$response->json('data.id').'/approve')
            ->assertForbidden()
            ->assertJsonPath('ability', 'endpoint.update.approve')
            ->assertJsonPath('message', 'You cannot approve or reject your own request. A different authorized approver must decide it.');
    }

    #[Test]
    public function request_validation_rejects_non_structured_identifiers(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload([
                'kind' => 'windows_update',
                'identifiers' => ['$(whoami)'],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('identifiers');

        $this->actingAs($editor)
            ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload([
                'kind' => 'winget',
                'identifiers' => ['7zip.7zip; rm -rf /'],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('identifiers');

        foreach ([
            ['apt', ['-y']],
            ['apt', ['openssl; whoami']],
            ['dnf', ['openssl;rm']],
            ['brew', ['--force']],
            ['softwareupdate', ['$(id)']],
            ['softwareupdate', ['-i']],
        ] as [$kind, $identifiers]) {
            $this->actingAs($editor)
                ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload([
                    'kind' => $kind,
                    'identifiers' => $identifiers,
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('identifiers');
        }

        $this->actingAs($editor)
            ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload(['kind' => 'shell', 'identifiers' => ['id']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
    }

    #[Test]
    public function linux_and_macos_update_kinds_accept_exact_identifiers(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        foreach ([
            ['apt', ['openssl', 'g++']],
            ['dnf', ['openssl-libs', 'kernel-core']],
            ['brew', ['node@22', 'user/tap/formula']],
            ['softwareupdate', ['macOS Sequoia 15.2-24C101']],
        ] as [$kind, $identifiers]) {
            $this->actingAs($editor)
                ->postJson('/api/v1/endpoint-update-jobs', $this->jobPayload([
                    'kind' => $kind,
                    'identifiers' => $identifiers,
                ]))
                ->assertCreated()
                ->assertJsonPath('data.kind', $kind)
                ->assertJsonPath('data.identifiers', $identifiers);
        }

        $this->assertNull(EndpointUpdateJob::identifierProblem('apt', ['openssl']));
        $this->assertNotNull(EndpointUpdateJob::identifierProblem('unknown', ['openssl']));
    }

    #[Test]
    public function an_admin_can_reject_with_a_reason(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $admin = User::factory()->create(['role' => UserRole::Admin, 'mfa_verified_at' => now()]);
        $job = $this->job(['requested_by' => $editor->id]);

        $this->actingAs($admin)
            ->postJson("/api/v1/endpoint-update-jobs/{$job->id}/reject", [])
            ->assertUnprocessable();

        $this->actingAs($admin)
            ->postJson("/api/v1/endpoint-update-jobs/{$job->id}/reject", ['reason' => 'out of change window'])
            ->assertOk()
            ->assertJsonPath('data.status', EndpointUpdateJob::STATUS_REJECTED)
            ->assertJsonPath('data.decision_note', 'out of change window');
    }

    #[Test]
    public function an_agent_only_sees_and_claims_jobs_for_its_own_client_asset_and_window(): void
    {
        $job = $this->job(['status' => EndpointUpdateJob::STATUS_APPROVED]);
        $otherAsset = $this->job([
            'asset_identifier' => 'other-host',
            'status' => EndpointUpdateJob::STATUS_APPROVED,
        ]);
        $future = $this->job([
            'asset_identifier' => 'test-laptop',
            'status' => EndpointUpdateJob::STATUS_APPROVED,
            'maintenance_after' => Carbon::now()->addHour(),
        ]);

        $token = $this->agentToken();
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/agent/update-jobs?asset_identifier=TEST-LAPTOP', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $job->id);

        $this->postJson("/api/v1/agent/update-jobs/{$otherAsset->id}/claim", ['asset_identifier' => 'test-laptop'], $headers)
            ->assertNotFound();

        $this->postJson("/api/v1/agent/update-jobs/{$future->id}/claim", ['asset_identifier' => 'test-laptop'], $headers)
            ->assertStatus(409);

        $this->postJson("/api/v1/agent/update-jobs/{$job->id}/claim", ['asset_identifier' => 'test-laptop'], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', EndpointUpdateJob::STATUS_DISPATCHED);

        $this->postJson("/api/v1/agent/update-jobs/{$job->id}/claim", ['asset_identifier' => 'test-laptop'], $headers)
            ->assertStatus(409);
    }

    #[Test]
    public function an_agent_reports_results_only_after_claim_and_can_retry_idempotently(): void
    {
        $job = $this->job(['status' => EndpointUpdateJob::STATUS_APPROVED]);
        $token = $this->agentToken();
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->postJson("/api/v1/agent/update-jobs/{$job->id}/result", [
            'asset_identifier' => 'test-laptop',
            'success' => true,
        ], $headers)->assertStatus(409);

        $this->postJson("/api/v1/agent/update-jobs/{$job->id}/claim", ['asset_identifier' => 'test-laptop'], $headers)
            ->assertOk();

        $this->postJson("/api/v1/agent/update-jobs/{$job->id}/result", [
            'asset_identifier' => 'test-laptop',
            'success' => true,
            'installed' => ['KB123456'],
            'failed' => [],
            'reboot_required' => true,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', EndpointUpdateJob::STATUS_COMPLETED)
            ->assertJsonPath('data.result.success', true)
            ->assertJsonPath('data.result.reboot_required', true);

        $this->postJson("/api/v1/agent/update-jobs/{$job->id}/result", [
            'asset_identifier' => 'test-laptop',
            'success' => false,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', EndpointUpdateJob::STATUS_COMPLETED);

        $this->assertDatabaseHas('endpoint_update_jobs', [
            'id' => $job->id,
            'status' => EndpointUpdateJob::STATUS_COMPLETED,
        ]);
    }

    #[Test]
    public function agent_jobs_require_a_device_credential_and_scope(): void
    {
        $this->getJson('/api/v1/agent/update-jobs?asset_identifier=test-laptop')->assertUnauthorized();

        $legacy = User::factory()->create()->createToken('agent', ['evidence.write']);
        $legacy->accessToken->forceFill(['client_id' => 'endpoint-test'])->save();

        $this->withToken($legacy->plainTextToken)
            ->getJson('/api/v1/agent/update-jobs?asset_identifier=test-laptop')
            ->assertUnauthorized();

        $withoutScope = $this->enrollTestDevice('endpoint-test', 'test-laptop', abilities: ['evidence.write'])['token'];
        $this->withToken($withoutScope)
            ->getJson('/api/v1/agent/update-jobs?asset_identifier=test-laptop')
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function jobPayload(array $overrides = []): array
    {
        return array_merge([
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
            'hostname' => 'TEST-LAPTOP',
            'kind' => 'windows_update',
            'identifiers' => ['11111111-1111-1111-1111-111111111111'],
            'reason' => 'December security updates',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function job(array $overrides = []): EndpointUpdateJob
    {
        return EndpointUpdateJob::create(array_merge([
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
            'hostname' => 'TEST-LAPTOP',
            'kind' => 'windows_update',
            'identifiers' => ['11111111-1111-1111-1111-111111111111'],
            'status' => EndpointUpdateJob::STATUS_PENDING_APPROVAL,
            'reason' => 'December security updates',
            'requested_at' => now(),
        ], $overrides));
    }

    private function agentToken(): string
    {
        return $this->enrollTestDevice('endpoint-test', 'test-laptop')['token'];
    }
}
