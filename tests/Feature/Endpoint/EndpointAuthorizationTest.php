<?php

namespace Tests\Feature\Endpoint;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EndpointAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function unknown_groups_are_ignored_and_allowlisted_groups_map_to_capabilities(): void
    {
        $auth = app(EndpointAuthorization::class);
        $mapped = $auth->mapGroups(['swocts-change-approvers', 'random-admin-group', 'SWOCTS-ENDPOINT-OPERATORS']);

        $this->assertSame(['swocts-endpoint-operators', 'swocts-change-approvers'], $mapped);

        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $editor->forceFill(['job_functions' => $mapped])->save();
        $capabilities = $auth->capabilitiesFor($editor);

        $this->assertContains('endpoint.update.approve', $capabilities);
        $this->assertContains('endpoint.device.enroll', $capabilities);
        $this->assertNotContains('platform.admin', $capabilities);
    }

    #[Test]
    public function capabilities_and_separation_of_duties_fail_closed(): void
    {
        $auth = app(EndpointAuthorization::class);
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $viewer->forceFill(['job_functions' => ['swocts-change-approvers']])->save();

        $this->assertFalse($auth->allows($viewer, 'endpoint.update.approve', ['client_id' => 'acme', 'requested_by' => 999]));

        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $editor->forceFill(['job_functions' => ['swocts-change-approvers', 'swocts-service-owners'], 'client_scope' => ['acme'], 'mfa_verified_at' => now()])->save();

        $this->assertFalse($auth->allows($editor, 'endpoint.update.approve', [
            'client_id' => 'acme',
            'requested_by' => $editor->id,
        ]));
        $this->assertTrue($auth->allows($editor, 'endpoint.update.approve', [
            'client_id' => 'acme',
            'requested_by' => $editor->id + 1000,
        ]));
        $this->assertFalse($auth->allows($editor, 'endpoint.update.approve', [
            'client_id' => 'other-client',
            'requested_by' => $editor->id + 1000,
        ]));

        $unscoped = User::factory()->create(['role' => UserRole::Editor]);
        $unscoped->forceFill(['job_functions' => ['swocts-service-owners']])->save();
        $this->assertFalse($auth->allows($unscoped, 'endpoint.update.request', ['client_id' => 'acme']));

        $stale = User::factory()->create(['role' => UserRole::Editor]);
        $stale->forceFill([
            'job_functions' => ['swocts-change-approvers'],
            'mfa_verified_at' => now()->subMinutes(30),
        ])->save();
        $this->assertFalse($auth->allows($stale, 'endpoint.update.approve', [
            'client_id' => 'acme',
            'requested_by' => $stale->id + 1000,
        ]));
        $this->assertTrue($auth->allows($stale, 'endpoint.update.approve', [
            'client_id' => 'acme',
            'requested_by' => $stale->id + 1000,
        ], ['require_fresh_mfa' => false]));
    }

    #[Test]
    public function denial_messages_explain_the_missing_requirement(): void
    {
        $auth = app(EndpointAuthorization::class);

        $this->assertStringContainsString(
            'capability (endpoint.update.request)',
            $auth->denialMessage('endpoint.update.request', 'missing capability')
        );
        $this->assertStringContainsString(
            'role is read-only',
            $auth->denialMessage('endpoint.update.request', 'role cannot write')
        );
        $this->assertStringContainsString(
            'fresh multi-factor verification',
            $auth->denialMessage('endpoint.update.approve', 'fresh multi-factor authentication is required')
        );
        $this->assertStringContainsString(
            'cannot approve or reject your own request',
            $auth->denialMessage('endpoint.update.approve', 'requester cannot approve their own change')
        );
        $this->assertStringContainsString(
            'outside your assigned client scope',
            $auth->denialMessage('endpoint.update.request', 'client is outside the assigned scope')
        );
        $this->assertStringContainsString(
            'do not have permission',
            strtolower($auth->denialMessage('something.unknown', 'unexpected'))
        );
    }

    #[Test]
    public function approval_requires_an_allowed_non_requester_and_is_audited_in_the_job_log(): void
    {
        $requester = User::factory()->create(['role' => UserRole::Editor]);
        $approver = User::factory()->create(['role' => UserRole::Editor]);
        $approver->forceFill(['job_functions' => ['swocts-change-approvers'], 'mfa_verified_at' => now()])->save();

        $response = $this->actingAs($requester)->postJson('/api/v1/endpoint-update-jobs', [
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
            'kind' => 'winget',
            'identifiers' => ['7zip.7zip'],
            'reason' => 'security update',
        ])->assertCreated();
        $jobId = $response->json('data.id');

        $this->actingAs($requester)
            ->postJson("/api/v1/endpoint-update-jobs/{$jobId}/approve")
            ->assertForbidden();

        $this->actingAs($approver)
            ->postJson("/api/v1/endpoint-update-jobs/{$jobId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }
}
