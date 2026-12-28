<?php

namespace Tests\Feature\Assets;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\DiscoveryScan;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use App\Services\Assets\AgentCoverageReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgentCoverageReportTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_finds_undocumented_unmanaged_unowned_and_unscanned_assets(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Admin]);
        $web = Asset::factory()->create([
            'name' => 'web-01',
            'hostname' => 'web-01',
            'asset_tag' => 'AT-WEB-01',
            'assigned_to_user_id' => $owner->getKey(),
        ]);
        $db = Asset::factory()->create([
            'name' => 'db-01',
            'hostname' => 'db-01',
            'asset_tag' => 'AT-DB-01',
            'assigned_to_user_id' => $owner->getKey(),
            'ip_address' => '10.0.0.2',
        ]);

        $wazuh = $this->source('Wazuh', EvidenceSourceType::Wazuh);
        $patchmon = $this->source('PatchMon', EvidenceSourceType::Patchmon);

        $this->evidence($wazuh, 'wazuh:sca:001', AgentCoverageReport::WAZUH_EVIDENCE, [
            'source' => 'wazuh',
            'agent' => ['id' => '001', 'name' => 'db-01', 'status' => 'active'],
            'agentActive' => true,
            'fail' => 0,
            'invalid' => 0,
            'policyCount' => 1,
        ]);

        $this->evidence($patchmon, 'patchmon:db-01', AgentCoverageReport::PATCHMON_EVIDENCE, [
            'source' => 'patchmon',
            'host' => ['hostname' => 'db-01', 'ip' => '10.0.0.2'],
            'agentReporting' => true,
            'reportStatus' => 'success',
            'reportAgeDays' => 0,
            'securityUpdates' => 0,
            'outdatedPackages' => 0,
        ]);

        DiscoveryScan::create([
            'remote_id' => 'scan-db-01',
            'asset_id' => 'ode-db-01',
            'asset_name' => 'db-01',
            'profile_id' => 'profile-1',
            'profile_name' => 'Baseline',
            'status' => 'completed',
            'synced_at' => now(),
        ]);

        $this->evidence($wazuh, 'wazuh:sca:099', AgentCoverageReport::WAZUH_EVIDENCE, [
            'source' => 'wazuh',
            'agent' => ['id' => '099', 'name' => 'ghost-01', 'status' => 'active'],
            'agentActive' => true,
            'fail' => 0,
            'invalid' => 0,
        ]);

        $report = app(AgentCoverageReport::class)->build();
        $rows = collect($report['rows'])->keyBy('asset_name');

        $this->assertTrue($rows['web-01']['documented']);
        $this->assertContains('missing_wazuh', $rows['web-01']['gaps']);
        $this->assertContains('missing_patchmon', $rows['web-01']['gaps']);
        $this->assertContains('unscanned', $rows['web-01']['gaps']);
        $this->assertNotContains('unowned', $rows['web-01']['gaps']);

        $this->assertSame([], $rows['db-01']['gaps']);
        $this->assertSame('low', $rows['db-01']['priority']);

        $this->assertFalse($rows['ghost-01']['documented']);
        $this->assertContains('undocumented', $rows['ghost-01']['gaps']);
        $this->assertSame('critical', $rows['ghost-01']['priority']);
        $this->assertStringContainsString('Create an OpenGRC asset', $rows['ghost-01']['recommendation']);

        $this->assertSame(2, $report['summary']['assets_total']);
        $this->assertSame(1, $report['summary']['undocumented']);
        $this->assertTrue($report['sources']['wazuh']);
        $this->assertTrue($report['sources']['patchmon']);
        $this->assertTrue($report['sources']['discovery']);
        $this->assertFalse($report['sources']['netbox']);
    }

    #[Test]
    public function a_stale_agent_does_not_count_as_coverage(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Admin]);
        Asset::factory()->create([
            'name' => 'old-01',
            'hostname' => 'old-01',
            'asset_tag' => 'AT-OLD-01',
            'assigned_to_user_id' => $owner->getKey(),
        ]);

        $wazuh = $this->source('Wazuh', EvidenceSourceType::Wazuh);

        $this->evidence($wazuh, 'wazuh:sca:005', AgentCoverageReport::WAZUH_EVIDENCE, [
            'source' => 'wazuh',
            'agent' => ['id' => '005', 'name' => 'old-01', 'status' => 'active'],
            'agentActive' => true,
            'fail' => 0,
            'invalid' => 0,
        ], now()->subDays(10));

        $report = app(AgentCoverageReport::class)->build();
        $row = collect($report['rows'])->firstWhere('asset_name', 'old-01');

        $this->assertContains('stale_wazuh', $row['gaps']);
        $this->assertSame(0, $report['summary']['wazuh_covered']);
    }

    #[Test]
    public function an_unreachable_patchmon_host_is_not_counted_as_covered(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Admin]);
        Asset::factory()->create([
            'name' => 'patch-01',
            'hostname' => 'patch-01',
            'asset_tag' => 'AT-PATCH-01',
            'assigned_to_user_id' => $owner->getKey(),
        ]);

        $patchmon = $this->source('PatchMon', EvidenceSourceType::Patchmon);

        $this->evidence($patchmon, 'patchmon:patch-01', AgentCoverageReport::PATCHMON_EVIDENCE, [
            'source' => 'patchmon',
            'host' => ['hostname' => 'patch-01'],
            'error' => 'PatchMon returned 500',
        ]);

        $report = app(AgentCoverageReport::class)->build();
        $row = collect($report['rows'])->firstWhere('asset_name', 'patch-01');

        $this->assertFalse($row['patchmon']['reporting']);
        $this->assertContains('stale_patchmon', $row['gaps']);
        $this->assertSame(0, $report['summary']['patchmon_covered']);
    }

    #[Test]
    public function a_network_device_is_agentless_and_uses_network_posture_instead(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Admin]);
        Asset::factory()->create([
            'name' => 'edge-fw-01',
            'hostname' => 'edge-fw-01',
            'asset_tag' => 'AT-FW-01',
            'assigned_to_user_id' => $owner->getKey(),
            'asset_type_id' => $this->networkEquipmentType()->getKey(),
        ]);

        $posture = $this->source('Network posture', EvidenceSourceType::NetworkPosture);

        $this->evidence($posture, 'network:edge-fw-01', AgentCoverageReport::NETWORK_POSTURE_EVIDENCE, [
            'identity' => ['hostname' => 'edge-fw-01', 'managementAddress' => '10.0.10.1'],
            'collection' => ['configXml' => ['status' => 'ok']],
            'facts' => ['firmware' => ['version' => '24.7.11']],
        ]);

        DiscoveryScan::create([
            'remote_id' => 'scan-fw-01',
            'asset_id' => 'ode-fw-01',
            'asset_name' => 'edge-fw-01',
            'profile_id' => 'profile-1',
            'profile_name' => 'Baseline',
            'status' => 'completed',
            'synced_at' => now(),
        ]);

        $report = app(AgentCoverageReport::class)->build();
        $row = collect($report['rows'])->firstWhere('asset_name', 'edge-fw-01');

        $this->assertTrue($row['agentless']);
        $this->assertNotContains('missing_wazuh', $row['gaps']);
        $this->assertNotContains('missing_patchmon', $row['gaps']);
        $this->assertSame([], $row['gaps']);
        $this->assertSame(1, $report['summary']['agentless']);
        $this->assertSame(1, $report['summary']['network_posture_covered']);
        $this->assertSame(100.0, $report['summary']['network_posture_percent']);
        $this->assertTrue($report['sources']['network_posture']);
    }

    #[Test]
    public function a_network_device_without_a_capture_is_a_posture_gap_not_an_agent_gap(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Admin]);
        Asset::factory()->create([
            'name' => 'edge-fw-02',
            'hostname' => 'edge-fw-02',
            'asset_tag' => 'AT-FW-02',
            'assigned_to_user_id' => $owner->getKey(),
            'asset_type_id' => $this->networkEquipmentType()->getKey(),
        ]);

        $report = app(AgentCoverageReport::class)->build();
        $row = collect($report['rows'])->firstWhere('asset_name', 'edge-fw-02');

        $this->assertContains('missing_network_posture', $row['gaps']);
        $this->assertNotContains('missing_wazuh', $row['gaps']);
        $this->assertNotContains('missing_patchmon', $row['gaps']);
        $this->assertSame('high', $row['priority']);
        $this->assertStringContainsString('network posture collector', $row['recommendation']);
        $this->assertSame(0.0, $report['summary']['network_posture_percent']);
    }

    #[Test]
    public function a_stale_network_posture_capture_does_not_count_as_coverage(): void
    {
        $owner = User::factory()->create(['role' => UserRole::Admin]);
        Asset::factory()->create([
            'name' => 'edge-fw-03',
            'hostname' => 'edge-fw-03',
            'asset_tag' => 'AT-FW-03',
            'assigned_to_user_id' => $owner->getKey(),
            'asset_type_id' => $this->networkEquipmentType()->getKey(),
        ]);

        $posture = $this->source('Network posture', EvidenceSourceType::NetworkPosture);

        $this->evidence($posture, 'network:edge-fw-03', AgentCoverageReport::NETWORK_POSTURE_EVIDENCE, [
            'identity' => ['hostname' => 'edge-fw-03'],
            'collection' => ['configXml' => ['status' => 'ok']],
        ], now()->subDays(30));

        $report = app(AgentCoverageReport::class)->build();
        $row = collect($report['rows'])->firstWhere('asset_name', 'edge-fw-03');

        $this->assertContains('stale_network_posture', $row['gaps']);
        $this->assertSame(0, $report['summary']['network_posture_covered']);
    }

    #[Test]
    public function an_undocumented_network_device_is_not_blamed_for_missing_agents(): void
    {
        $posture = $this->source('Network posture', EvidenceSourceType::NetworkPosture);

        $this->evidence($posture, 'network:unknown-fw', AgentCoverageReport::NETWORK_POSTURE_EVIDENCE, [
            'identity' => ['hostname' => 'unknown-fw'],
            'collection' => ['configXml' => ['status' => 'ok']],
        ]);

        $report = app(AgentCoverageReport::class)->build();
        $row = collect($report['rows'])->firstWhere('asset_name', 'unknown-fw');

        $this->assertTrue($row['agentless']);
        $this->assertContains('undocumented', $row['gaps']);
        $this->assertNotContains('missing_wazuh', $row['gaps']);
        $this->assertNotContains('missing_patchmon', $row['gaps']);
        $this->assertSame('critical', $row['priority']);
    }

    protected function networkEquipmentType(): Taxonomy
    {
        return Taxonomy::query()->firstOrCreate(
            ['slug' => 'network-equipment', 'type' => 'asset'],
            ['name' => 'Network Equipment'],
        );
    }

    protected function source(string $name, EvidenceSourceType $type): EvidenceSource
    {
        return EvidenceSource::create([
            'name' => $name,
            'type' => $type,
            'enabled' => true,
            'configuration' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function evidence(
        EvidenceSource $source,
        string $externalId,
        string $type,
        array $payload,
        mixed $collectedAt = null,
    ): EvidenceRecord {
        return EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => $externalId,
            'evidence_type' => $type,
            'status' => ControlStatus::Effective,
            'collected_at' => $collectedAt ?? now(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);
    }
}
