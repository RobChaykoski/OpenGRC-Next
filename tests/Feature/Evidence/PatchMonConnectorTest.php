<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Services\Evidence\Connectors\PatchMonConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PatchMonConnectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    #[Test]
    public function it_normalises_a_host_into_patch_evidence(): void
    {
        $this->fakePatchMon();

        $records = iterator_to_array(
            app(PatchMonConnector::class)->collect($this->source())
        );

        $this->assertCount(1, $records);

        $evidence = $records[0];

        $this->assertSame('patchmon:web-01', $evidence->externalId);
        $this->assertSame(PatchMonConnector::EVIDENCE_TYPE, $evidence->evidenceType);
        $this->assertSame(ControlStatus::Failed, $evidence->status);
        $this->assertSame('web-01', $evidence->assetIdentifier);
        $this->assertSame('SI-2', $evidence->controlIdentifier);
        $this->assertSame('2026-11-17T09:00:00Z', $evidence->collectedAt->toIso8601ZuluString());

        $this->assertSame(12, $evidence->payload['securityUpdates']);
        $this->assertSame(274, $evidence->payload['outdatedPackages']);
        $this->assertSame(1251, $evidence->payload['totalInstalledPackages']);
        $this->assertTrue($evidence->payload['needsReboot']);
        $this->assertTrue($evidence->payload['agentReporting']);
        $this->assertSame('success', $evidence->payload['reportStatus']);
        $this->assertSame(['Prod'], $evidence->payload['host']['groups']);
    }

    #[Test]
    public function every_request_is_a_read_request_with_basic_auth(): void
    {
        $this->fakePatchMon();

        iterator_to_array(app(PatchMonConnector::class)->collect($this->source()));

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->hasHeader('Authorization'));
        Http::assertSentCount(5);
    }

    #[Test]
    public function a_missing_or_failed_report_is_unknown_not_effective(): void
    {
        $this->fakePatchMon([
            'https://patchmon.test/api/hosts/h1/package_reports' => Http::response([
                'reports' => [],
            ]),
        ]);

        $records = iterator_to_array(
            app(PatchMonConnector::class)->collect($this->source())
        );

        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertFalse($records[0]->payload['agentReporting']);
        $this->assertNull($records[0]->payload['reportStatus']);
    }

    #[Test]
    public function one_unreachable_host_does_not_fail_the_whole_collection(): void
    {
        $this->fakePatchMon([
            'https://patchmon.test/api/hosts/h1/stats' => Http::response([], 500),
        ]);

        $records = iterator_to_array(
            app(PatchMonConnector::class)->collect($this->source())
        );

        $this->assertCount(1, $records);
        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertArrayHasKey('error', $records[0]->payload);
    }

    #[Test]
    public function a_failed_agent_queue_is_unknown_not_a_clean_host(): void
    {
        $this->fakePatchMon([
            'https://patchmon.test/api/hosts/h1/stats' => Http::response([
                'security_updates' => 0,
                'outdated_packages' => 0,
                'total_installed_packages' => 10,
            ]),
            'https://patchmon.test/api/hosts/h1/system' => Http::response([
                'needs_reboot' => false,
            ]),
            'https://patchmon.test/api/hosts/h1/package_reports' => Http::response([
                'reports' => [[
                    'date' => '2026-11-17T09:00:00Z',
                    'status' => 'success',
                ]],
            ]),
            'https://patchmon.test/api/hosts/h1/agent_queue' => Http::response([
                'queue_status' => ['failed' => 2],
            ]),
        ]);

        $records = iterator_to_array(
            app(PatchMonConnector::class)->collect($this->source())
        );

        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertFalse($records[0]->payload['agentReporting']);
    }

    #[Test]
    public function missing_package_statistics_are_unknown_not_effective(): void
    {
        $this->fakePatchMon([
            'https://patchmon.test/api/hosts/h1/stats' => Http::response([
                'total_installed_packages' => 10,
            ]),
        ]);

        $records = iterator_to_array(
            app(PatchMonConnector::class)->collect($this->source())
        );

        $this->assertSame(ControlStatus::Unknown, $records[0]->status);
        $this->assertArrayHasKey('error', $records[0]->payload);
    }

    #[Test]
    public function patch_policies_are_opt_in_and_use_the_internal_policy_read_user(): void
    {
        $this->fakePatchMon(overrides: [
            'https://patchmon.test/api/v1/auth/login' => Http::response(['token' => 'session-token']),
            'https://patchmon.test/api/v1/host-groups' => Http::response([
                ['id' => 'g1', 'name' => 'Prod'],
            ]),
            'https://patchmon.test/api/v1/patching/policies' => Http::response([
                [
                    'id' => 'p1',
                    'name' => 'Monthly patching',
                    'description' => 'Patch production monthly',
                    'patch_delay_type' => 'scheduled',
                    'delay_minutes' => null,
                    'fixed_time_utc' => '03:00',
                    'timezone' => 'UTC',
                    '_count' => ['assignments' => 1, 'exclusions' => 1],
                ],
                [
                    'id' => 'p2',
                    'name' => 'Draft policy',
                    'description' => 'Not assigned yet',
                    'patch_delay_type' => 'immediate',
                    'delay_minutes' => null,
                    'fixed_time_utc' => null,
                    'timezone' => null,
                    '_count' => ['assignments' => 0, 'exclusions' => 0],
                ],
            ]),
            'https://patchmon.test/api/v1/patching/policies/p1' => Http::response([
                'id' => 'p1',
                'name' => 'Monthly patching',
                'description' => 'Patch production monthly',
                'patch_delay_type' => 'scheduled',
                'fixed_time_utc' => '03:00',
                'timezone' => 'UTC',
                'assignments' => [
                    ['id' => 'a1', 'target_type' => 'host', 'target_id' => 'h1'],
                    ['id' => 'a2', 'target_type' => 'host_group', 'target_id' => 'g1'],
                ],
                'exclusions' => [
                    ['id' => 'e1', 'host_id' => 'h1', 'hosts' => ['friendly_name' => 'Web 01', 'hostname' => 'web-01']],
                ],
                'updated_at' => '2026-11-17T09:00:00Z',
            ]),
            'https://patchmon.test/api/v1/patching/policies/p2' => Http::response([
                'id' => 'p2',
                'name' => 'Draft policy',
                'description' => 'Not assigned yet',
                'patch_delay_type' => 'immediate',
                'assignments' => [],
                'exclusions' => [],
                'updated_at' => '2026-11-17T09:00:00Z',
            ]),
        ], baseUrl: 'https://patchmon.test/api/v1/api');

        $source = $this->source([
            'base_url' => 'https://patchmon.test/api/v1/api',
            'collect_patch_policies' => true,
            'patching_username' => 'opengrc-reader',
            'patching_password' => 'policy-secret',
        ]);

        $records = iterator_to_array(app(PatchMonConnector::class)->collect($source));

        $this->assertCount(2, $records);

        $policy = collect($records)->firstWhere('evidenceType', PatchMonConnector::PATCH_POLICY_EVIDENCE_TYPE);
        $this->assertNotNull($policy);
        $this->assertSame('patchmon:patch-policy', $policy->externalId);
        $this->assertSame(ControlStatus::Failed, $policy->status);
        $this->assertSame(2, $policy->payload['policyCount']);
        $this->assertSame(1, $policy->payload['assignedPolicies']);
        $this->assertSame(1, $policy->payload['unassignedPolicies']);
        $this->assertSame(1, $policy->payload['exclusionCount']);
        $this->assertSame('2026-11-17T09:00:00Z', $policy->collectedAt->toIso8601ZuluString());

        $policies = collect($policy->payload['policies'])->keyBy('name');
        $this->assertSame('Web 01', $policies['Monthly patching']['assignments'][0]['targetName']);
        $this->assertSame('Prod', $policies['Monthly patching']['assignments'][1]['targetName']);
        $this->assertSame('Web 01', $policies['Monthly patching']['exclusions'][0]['friendlyName']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/v1/auth/login')
            && $request['username'] === 'opengrc-reader'
            && $request['password'] === 'policy-secret');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_ends_with($request->url(), '/api/v1/patching/policies')
            && $request->hasHeader('Authorization', 'Bearer session-token'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET'
            && ! str_ends_with($request->url(), '/api/v1/auth/login'));
    }

    #[Test]
    public function patch_policy_collection_requires_a_policy_reader_credential(): void
    {
        $this->fakePatchMon();

        $source = $this->source([
            'collect_patch_policies' => true,
            'patching_username' => 'opengrc-reader',
            'patching_password' => null,
        ]);

        $this->expectException(InvalidArgumentException::class);

        iterator_to_array(app(PatchMonConnector::class)->collect($source));
    }

    #[Test]
    public function a_source_without_a_base_url_is_rejected(): void
    {
        $source = $this->source(['base_url' => null]);

        $this->expectException(InvalidArgumentException::class);

        iterator_to_array(app(PatchMonConnector::class)->collect($source));
    }

    protected function source(array $overrides = []): EvidenceSource
    {
        return EvidenceSource::create([
            'name' => 'PatchMon test',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'configuration' => array_merge([
                'base_url' => 'https://patchmon.test/api',
                'username' => 'opengrc',
                'password' => 'secret',
                'control_identifier' => 'SI-2',
            ], $overrides),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function fakePatchMon(array $overrides = [], string $baseUrl = 'https://patchmon.test/api'): void
    {
        $base = rtrim($baseUrl, '/');

        Http::fake(array_merge([
            $base.'/hosts' => Http::response([
                'hosts' => [[
                    'id' => 'h1',
                    'hostname' => 'web-01',
                    'friendly_name' => 'Web 01',
                    'ip' => '10.0.0.10',
                    'host_groups' => [['id' => 'g1', 'name' => 'Prod']],
                ]],
                'total' => 1,
            ]),
            $base.'/hosts/h1/stats' => Http::response([
                'security_updates' => 12,
                'outdated_packages' => 274,
                'total_installed_packages' => 1251,
                'total_repos' => 887,
            ]),
            $base.'/hosts/h1/system' => Http::response([
                'needs_reboot' => true,
                'kernel_version' => '7.3.3',
            ]),
            $base.'/hosts/h1/package_reports' => Http::response([
                'reports' => [[
                    'date' => '2026-11-17T09:00:00Z',
                    'status' => 'success',
                    'security_updates' => 12,
                    'outdated_packages' => 274,
                ]],
            ]),
            $base.'/hosts/h1/agent_queue' => Http::response([
                'queue_status' => [
                    'active' => 0,
                    'waiting' => 0,
                    'failed' => 0,
                    'delayed' => 0,
                ],
            ]),
        ], $overrides));
    }
}
