<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportAssetInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_and_enriches_assets_from_scanopy_hosts(): void
    {
        $owner = User::factory()->create([
            'name' => 'Rob Chaykoski',
            'email' => 'rob@swocts.com',
        ]);

        $existing = Asset::query()->create([
            'asset_tag' => 'NGXPM',
            'name' => 'NGINXProxyManager',
            'hostname' => 'NGXPM',
            'ip_address' => '172.16.16.11',
            'assigned_to_user_id' => $owner->getKey(),
        ]);

        $inventory = [
            [
                'display_name' => 'NGXPM',
                'hostname' => 'NGXPM',
                'device_type' => 'Server',
                'ip_addresses' => [
                    ['ip_address' => '172.16.16.11', 'mac_address' => 'AA:BB:CC:DD:EE:FF'],
                ],
                'os' => ['name' => 'Ubuntu', 'version' => '24.04'],
                'services' => [['name' => 'Nginx Proxy Manager']],
            ],
            [
                'display_name' => 'OCR',
                'hostname' => null,
                'device_type' => 'Server',
                'ip_addresses' => [
                    ['ip_address' => '172.16.16.41', 'mac_address' => '11:22:33:44:55:66'],
                ],
                'os' => ['name' => 'Ubuntu'],
                'services' => [['name' => 'Authentik'], ['name' => 'SSH']],
            ],
        ];

        $this->artisan('opengrc:assets:import', [
            'file' => $this->writeInventory($inventory),
        ])->assertSuccessful();

        $existing->refresh();
        $this->assertSame('AA:BB:CC:DD:EE:FF', $existing->mac_address);
        $this->assertSame('Ubuntu', $existing->operating_system);
        $this->assertSame('24.04', $existing->os_version);

        $ocr = Asset::query()->where('ip_address', '172.16.16.41')->sole();
        $this->assertSame('OCR', $ocr->name);
        $this->assertSame($owner->getKey(), $ocr->assigned_to_user_id);
        $this->assertStringContainsString('Discovered by Scanopy', (string) $ocr->notes);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $inventory = [[
            'display_name' => 'OCR',
            'hostname' => null,
            'device_type' => 'Server',
            'ip_addresses' => [['ip_address' => '172.16.16.41']],
        ]];

        $this->artisan('opengrc:assets:import', [
            'file' => $this->writeInventory($inventory),
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, Asset::query()->count());
    }

    /**
     * @param  list<array<string, mixed>>  $inventory
     */
    private function writeInventory(array $inventory): string
    {
        $path = tempnam(sys_get_temp_dir(), 'scanopy-');
        file_put_contents($path, json_encode($inventory, JSON_THROW_ON_ERROR));

        return $path;
    }
}
