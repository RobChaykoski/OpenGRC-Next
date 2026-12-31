<?php

namespace Tests\Feature\Console;

use App\Enums\UserRole;
use App\Models\EndpointPolicyBundle;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use App\Services\Endpoint\EndpointCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EnrollsEndpointDevice;
use Tests\TestCase;

class EndpointOperationsCommandsTest extends TestCase
{
    use EnrollsEndpointDevice, RefreshDatabase;

    #[Test]
    public function enrollment_token_command_issues_a_one_time_token_and_enforces_authorization(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $exit = Artisan::call('opengrc:endpoint:enroll-token', [
            '--client' => 'endpoint-test',
            '--asset' => 'TEST-LAPTOP',
            '--actor' => $admin->email,
        ]);
        $this->assertSame(0, $exit);

        $output = Artisan::output();
        $this->assertStringContainsString('Token (shown once): ogr_enroll_', $output);
        $this->assertSame(1, preg_match('/Token \(shown once\): (\S+)/', $output, $matches));
        $plain = $matches[1];
        $this->assertDatabaseHas('endpoint_enrollment_tokens', [
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
            'token_hash' => app(EndpointCredentialService::class)->hashToken($plain),
        ]);

        $this->artisan('opengrc:endpoint:enroll-token', [
            '--client' => 'endpoint-test',
            '--asset' => 'test-laptop',
            '--actor' => $viewer->email,
        ])->assertFailed();
    }

    #[Test]
    public function device_listing_and_revocation_commands_work_and_cancel_jobs(): void
    {
        $enrolled = $this->enrollTestDevice();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $job = EndpointUpdateJob::create([
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
            'kind' => 'winget',
            'identifiers' => ['7zip.7zip'],
            'status' => EndpointUpdateJob::STATUS_APPROVED,
            'reason' => 'test',
            'requested_at' => now(),
        ]);

        $this->artisan('opengrc:endpoint:devices', ['--client' => 'endpoint-test'])
            ->expectsOutputToContain('test-laptop')
            ->assertSuccessful();

        $this->artisan('opengrc:endpoint:device:revoke', [
            'device' => $enrolled['device']->id,
            '--reason' => 'command test',
            '--actor' => $admin->email,
        ])->assertSuccessful();

        $this->assertDatabaseHas('endpoint_devices', [
            'id' => $enrolled['device']->id,
            'status' => 'revoked',
            'revoke_reason' => 'command test',
        ]);
        $this->assertDatabaseHas('endpoint_update_jobs', [
            'id' => $job->id,
            'status' => EndpointUpdateJob::STATUS_CANCELLED,
        ]);
    }

    #[Test]
    public function update_job_commands_enforce_request_approval_and_rejection_rules(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->artisan('opengrc:endpoint:update-job:request', [
            '--client' => 'endpoint-test',
            '--asset' => 'test-laptop',
            '--kind' => 'winget',
            '--id' => ['7zip.7zip'],
            '--reason' => 'security update',
            '--actor' => $editor->email,
        ])->assertSuccessful();

        $job = EndpointUpdateJob::query()->latest('id')->firstOrFail();
        $this->assertSame(EndpointUpdateJob::STATUS_PENDING_APPROVAL, $job->status);
        $this->assertSame($editor->id, $job->requested_by);

        $this->artisan('opengrc:endpoint:update-job:list', ['--status' => 'pending_approval'])
            ->expectsOutputToContain('7zip.7zip')
            ->assertSuccessful();

        $this->artisan('opengrc:endpoint:update-job:approve', [
            'job' => $job->id,
            '--actor' => $editor->email,
        ])->assertFailed();

        $this->artisan('opengrc:endpoint:update-job:approve', [
            'job' => $job->id,
            '--actor' => $admin->email,
        ])->assertSuccessful();
        $job->refresh();
        $this->assertSame(EndpointUpdateJob::STATUS_APPROVED, $job->status);
        $this->assertSame($admin->id, $job->decided_by);

        $own = $this->requestJob($admin, 'win', '11111111-1111-1111-1111-111111111111');
        $this->artisan('opengrc:endpoint:update-job:approve', [
            'job' => $own->id,
            '--actor' => $admin->email,
        ])->assertFailed();

        $this->artisan('opengrc:endpoint:update-job:reject', [
            'job' => $own->id,
            '--actor' => $admin->email,
            '--reason' => 'out of window',
        ])->assertFailed();

        $other = $this->requestJob($editor, 'win', '11111111-1111-1111-1111-111111111111');
        $this->artisan('opengrc:endpoint:update-job:reject', [
            'job' => $other->id,
            '--actor' => $admin->email,
            '--reason' => 'out of window',
        ])->assertSuccessful();
        $this->assertDatabaseHas('endpoint_update_jobs', [
            'id' => $other->id,
            'status' => EndpointUpdateJob::STATUS_REJECTED,
            'decision_note' => 'out of window',
        ]);

        $this->artisan('opengrc:endpoint:update-job:request', [
            '--client' => 'endpoint-test',
            '--asset' => 'test-laptop',
            '--kind' => 'winget',
            '--id' => ['$(whoami)'],
            '--reason' => 'bad',
            '--actor' => $editor->email,
        ])->assertFailed();

        $this->artisan('opengrc:endpoint:update-job:request', [
            '--client' => 'endpoint-test',
            '--asset' => 'test-laptop',
            '--kind' => 'apt',
            '--id' => ['openssl'],
            '--reason' => 'security update',
            '--actor' => $editor->email,
        ])->assertSuccessful();
        $aptJob = EndpointUpdateJob::query()->where('kind', 'apt')->latest('id')->firstOrFail();
        $this->assertSame(['openssl'], $aptJob->identifiers);

        $this->artisan('opengrc:endpoint:update-job:request', [
            '--client' => 'endpoint-test',
            '--asset' => 'test-laptop',
            '--kind' => 'softwareupdate',
            '--id' => ['-i'],
            '--reason' => 'bad',
            '--actor' => $editor->email,
        ])->assertFailed();
    }

    #[Test]
    public function policy_listing_command_shows_published_bundles(): void
    {
        EndpointPolicyBundle::create([
            'version' => 'v1',
            'payload_sha256' => str_repeat('a', 64),
            'envelope' => ['schema' => 'opengrc.policy-bundle/v1', 'payload' => 'e30=', 'signature' => 'c2ln'],
            'published_at' => Carbon::parse('2026-12-31T00:00:00Z'),
        ]);

        $this->artisan('opengrc:endpoint:policy:list')
            ->expectsOutputToContain('v1')
            ->expectsOutputToContain('opengrc.policy-bundle/v1')
            ->assertSuccessful();
    }

    private function requestJob(User $actor, string $kind, string $identifier): EndpointUpdateJob
    {
        return EndpointUpdateJob::create([
            'client_id' => 'endpoint-test',
            'asset_identifier' => 'test-laptop',
            'kind' => $kind === 'win' ? 'windows_update' : $kind,
            'identifiers' => [$identifier],
            'status' => EndpointUpdateJob::STATUS_PENDING_APPROVAL,
            'reason' => 'test',
            'requested_by' => $actor->id,
            'requested_at' => now(),
        ]);
    }
}
