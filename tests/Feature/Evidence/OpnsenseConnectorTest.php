<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Services\Evidence\ConnectorRegistry;
use App\Services\Evidence\Connectors\OpnsenseConnector;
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
        $this->assertArrayNotHasKey('key', $record->payload);
        $this->assertArrayNotHasKey('secret', $record->payload);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_ends_with($request->url(), '/api/core/firmware/status')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('api-key:api-secret')));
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
