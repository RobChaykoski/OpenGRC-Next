<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Services\Evidence\ConnectorRegistry;
use App\Services\Evidence\Connectors\OpnsenseConnector;
use App\Services\Evidence\ValidationRuleEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpnsenseConnectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    #[Test]
    public function it_records_up_to_date_firmware_status_with_basic_auth(): void
    {
        Http::fake([
            'https://opnsense.test/api/core/firmware/status' => Http::response($this->firmwareStatus(), 200),
            'https://opnsense.test/api/core/system/status' => Http::response([
                'metadata' => [
                    'system' => ['title' => 'System', 'status' => 2, 'message' => 'No pending messages'],
                    'subsystems' => [],
                ],
            ], 200),
            'https://opnsense.test/api/interfaces/overview/interfacesInfo' => Http::response([
                'total' => 2,
                'rowCount' => 2,
                'current' => 1,
                'rows' => [
                    [
                        'identifier' => 'wan',
                        'description' => 'WAN',
                        'status' => 'up',
                        'enabled' => '1',
                        'link_type' => 'ethernet',
                        'mtu' => '1500',
                        'ipv4' => [['ipaddr' => '203.0.113.1']],
                        'ipv6' => [],
                        'gateways' => [['name' => 'WAN_GW']],
                        'macaddr' => 'should-not-be-stored',
                    ],
                    [
                        'identifier' => 'lan',
                        'description' => 'LAN',
                        'status' => 'down',
                        'enabled' => '0',
                        'link_type' => 'ethernet',
                        'mtu' => '1500',
                        'ipv4' => [],
                        'ipv6' => [],
                        'gateways' => [],
                    ],
                ],
            ], 200),
            'https://opnsense.test/api/diagnostics/system/system_information' => Http::response([
                'name' => 'firewall.example',
                'versions' => ['OPNsense 26.7.11p3-amd64', 'FreeBSD 15.1-RELEASE-p8', 'OpenSSL 3.5.10'],
                'updates' => [],
            ], 200),
            'https://opnsense.test/api/diagnostics/system/system_resources' => Http::response([
                'memory' => ['total' => '1000', 'used' => '250'],
            ], 200),
            'https://opnsense.test/api/diagnostics/interface/get_interface_statistics' => Http::response([
                'statistics' => [
                    'wan' => ['name' => 're0', 'received-packets' => 10, 'received-bytes' => 1000, 'received-errors' => 1, 'sent-packets' => 20, 'sent-bytes' => 2000, 'send-errors' => 2, 'dropped-packets' => 3, 'collisions' => 4, 'address' => 'should-not-be-stored'],
                ],
            ], 200),
            'https://opnsense.test/api/routes/gateway/status' => Http::response([
                'items' => [
                    ['name' => 'WAN_DHCP', 'status' => 'none', 'status_translated' => 'Online', 'loss' => '0.0', 'delay' => '1.2', 'stddev' => '0.1', 'address' => '203.0.113.1'],
                ],
                'status' => 'ok',
            ], 200),
            'https://opnsense.test/api/diagnostics/interface/get_routes' => Http::response([
                ['destination' => '0.0.0.0/1', 'gateway' => '203.0.113.1'],
                ['destination' => '128.0.0.0/1', 'gateway' => '203.0.113.1'],
                ['destination' => '192.168.1.0/24', 'gateway' => 'link#1'],
            ], 200),
            'https://opnsense.test/api/diagnostics/interface/get_arp' => Http::response([
                ['ip' => '203.0.113.9', 'mac' => '00:11:22:33:44:55', 'expired' => false, 'permanent' => false],
                ['ip' => '203.0.113.10', 'mac' => '00:11:22:33:44:66', 'expired' => true, 'permanent' => true],
            ], 200),
        ]);

        $records = iterator_to_array(app(OpnsenseConnector::class)->collect($this->source()));

        $this->assertCount(1, $records);
        $record = $records[0];

        $this->assertSame('opnsense:firmware', $record->externalId);
        $this->assertSame(OpnsenseConnector::EVIDENCE_TYPE, $record->evidenceType);
        $this->assertSame(ControlStatus::Effective, $record->status);
        $this->assertSame('OPNsense firewall', $record->assetIdentifier);
        $this->assertSame('26.7.11p3', $record->payload['product_version']);
        $this->assertSame('26.7', $record->payload['product_series']);
        $this->assertFalse($record->payload['needs_reboot']);
        $this->assertSame(0, $record->payload['upgrade_package_count']);
        $this->assertSame(0, $record->payload['new_package_count']);
        $this->assertTrue($record->payload['system']['ok']);
        $this->assertSame(2, $record->payload['interfaces']['total']);
        $this->assertSame(1, $record->payload['interfaces']['up']);
        $this->assertSame(1, $record->payload['interfaces']['down']);
        $this->assertSame(1, $record->payload['interfaces']['enabled']);
        $this->assertSame('wan', $record->payload['interfaces']['details'][0]['identifier']);
        $this->assertTrue($record->payload['interfaces']['details'][0]['has_ipv4']);
        $this->assertSame(['OPNsense 26.7.11p3-amd64', 'FreeBSD 15.1-RELEASE-p8', 'OpenSSL 3.5.10'], $record->payload['system_information']['versions']);
        $this->assertSame(25.0, $record->payload['resources']['memory_used_percent']);
        $this->assertSame(10, $record->payload['interface_statistics']['received_packets']);
        $this->assertSame(2000, $record->payload['interface_statistics']['sent_bytes']);
        $this->assertSame(10, $record->payload['interface_statistics']['error_total']);
        $this->assertSame('WAN_DHCP', $record->payload['gateways'][0]['name']);
        $this->assertSame(1, $record->payload['gateway_summary']['total']);
        $this->assertSame(1, $record->payload['gateway_summary']['online']);
        $this->assertSame(0, $record->payload['gateway_summary']['down']);
        $this->assertSame(1.2, $record->payload['gateway_summary']['max_delay_ms']);
        $this->assertSame(3, $record->payload['routes']['total']);
        $this->assertSame(2, $record->payload['routes']['default_routes']);
        $this->assertSame(2, $record->payload['arp']['total']);
        $this->assertSame(1, $record->payload['arp']['expired']);
        $this->assertSame([], $record->payload['errors']);
        $this->assertStringNotContainsString('should-not-be-stored', json_encode($record->payload) ?: '');
        $this->assertStringNotContainsString('203.0.113.1', json_encode($record->payload) ?: '');
        $this->assertStringNotContainsString('203.0.113.9', json_encode($record->payload) ?: '');
        $this->assertStringNotContainsString('00:11:22:33:44:55', json_encode($record->payload) ?: '');
        $this->assertArrayNotHasKey('key', $record->payload);
        $this->assertArrayNotHasKey('secret', $record->payload);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_ends_with($request->url(), '/api/core/firmware/status')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('api-key:api-secret')));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/core/system/status'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/interfaces/overview/interfacesInfo'));
    }

    #[Test]
    public function pending_upgrades_or_reboot_need_make_firmware_not_effective(): void
    {
        Http::fake([
            'https://opnsense.test/api/core/firmware/status' => Http::response($this->firmwareStatus([
                'upgrade_packages' => ['os-openssh-1.2', 'os-squid-1.3'],
                'new_packages' => ['os-wireguard'],
                'needs_reboot' => '1',
                'last_check' => 'Tue Dec 29 03:42:22 UTC 2026',
            ]), 200),
        ]);

        $record = iterator_to_array(app(OpnsenseConnector::class)->collect($this->source()))[0];

        $this->assertSame(ControlStatus::Failed, $record->status);
        $this->assertTrue($record->payload['needs_reboot']);
        $this->assertSame(2, $record->payload['upgrade_package_count']);
        $this->assertSame(['os-openssh-1.2', 'os-squid-1.3'], $record->payload['upgrade_packages']);
        $this->assertSame(1, $record->payload['new_package_count']);
        $this->assertSame('Tue Dec 29 03:42:22 UTC 2026', $record->payload['last_check']);
    }

    #[Test]
    public function the_network_health_rule_passes_healthy_fails_degraded_and_unknown_missing_data(): void
    {
        $definition = [
            'match' => ['evidence_type' => 'opnsense-firmware'],
            'assert' => [
                ['op' => 'eq', 'path' => 'system.ok', 'value' => true],
                ['op' => 'lte', 'path' => 'resources.memory_used_percent', 'value' => 90],
                ['op' => 'gt', 'path' => 'gateway_summary.total', 'value' => 0],
                ['op' => 'eq', 'path' => 'gateway_summary.down', 'value' => 0],
                ['op' => 'eq', 'path' => 'interface_statistics.error_total', 'value' => 0],
                ['op' => 'gt', 'path' => 'routes.default_routes', 'value' => 0],
                ['op' => 'eq', 'path' => 'arp.expired', 'value' => 0],
                ['op' => 'lte', 'path' => 'evidenceAgeDays', 'value' => 1],
            ],
        ];
        $healthy = [
            'system' => ['ok' => true],
            'resources' => ['memory_used_percent' => 29.8],
            'gateway_summary' => ['total' => 1, 'down' => 0],
            'interface_statistics' => ['error_total' => 0],
            'routes' => ['default_routes' => 2],
            'arp' => ['expired' => 0],
            'evidenceAgeDays' => 0,
        ];
        $evaluator = app(ValidationRuleEvaluator::class);

        $this->assertSame(ControlStatus::Effective, $evaluator->evaluate($definition, $healthy)['status']);
        $this->assertSame(ControlStatus::Failed, $evaluator->evaluate($definition, array_merge($healthy, [
            'interface_statistics' => ['error_total' => 3],
        ]))['status']);
        $this->assertSame(ControlStatus::Failed, $evaluator->evaluate($definition, array_merge($healthy, [
            'gateway_summary' => ['total' => 1, 'down' => 1],
        ]))['status']);

        $missing = $healthy;
        unset($missing['resources']);
        $this->assertSame(ControlStatus::Unknown, $evaluator->evaluate($definition, $missing)['status']);
    }

    #[Test]
    public function a_missing_credential_is_rejected_before_any_request(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('API key and secret');

        iterator_to_array(app(OpnsenseConnector::class)->collect($this->source([
            'configuration' => [
                'base_url' => 'https://opnsense.test',
                'key' => '',
                'secret' => '',
            ],
        ])));
    }

    #[Test]
    public function the_connector_is_registered_for_the_opnsense_source_type(): void
    {
        $connector = app(ConnectorRegistry::class)->for($this->source());

        $this->assertInstanceOf(OpnsenseConnector::class, $connector);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function firmwareStatus(array $overrides = []): array
    {
        return array_merge([
            'product_id' => 'opnsense',
            'product_version' => '26.7.11p3',
            'product_series' => '26.7',
            'product_abi' => '26.7',
            'os_version' => 'FreeBSD 15.1-RELEASE-p8',
            'connection' => 'ok',
            'repository' => 'ok',
            'status' => 'ok',
            'status_msg' => '',
            'needs_reboot' => '0',
            'upgrade_needs_reboot' => '0',
            'upgrade_packages' => [],
            'new_packages' => [],
            'last_check' => 'Tue Dec 29 03:42:22 UTC 2026',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function source(array $overrides = []): EvidenceSource
    {
        return EvidenceSource::create(array_merge([
            'name' => 'OPNsense (production)',
            'type' => EvidenceSourceType::Opnsense,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://opnsense.test',
                'key' => 'api-key',
                'secret' => 'api-secret',
                'timeout' => 15,
            ],
        ], $overrides));
    }
}
