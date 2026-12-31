<?php

namespace Tests\Feature\Console;

use App\Models\EndpointPolicyBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class EndpointPolicyPublishTest extends TestCase
{
    use RefreshDatabase;

    public function test_keygen_and_publish_produce_a_valid_signed_bundle(): void
    {
        if (! function_exists('sodium_crypto_sign_detached')) {
            $this->markTestSkipped('The sodium extension is required.');
        }

        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'opengrc-policy-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $keyPath = $dir.DIRECTORY_SEPARATOR.'policy.key';
        $payloadPath = $dir.DIRECTORY_SEPARATOR.'policy.json';
        $payload = json_encode([
            'version' => '2026-12-31.1',
            'issued_at' => '2026-12-31T00:00:00Z',
            'checks' => [
                ['id' => 'req-7zip', 'type' => 'software_required', 'name' => '7-Zip', 'min_version' => '24.0'],
                ['id' => 'os-min', 'type' => 'os_version_min', 'value' => '10.0.19045'],
            ],
        ], JSON_UNESCAPED_SLASHES);
        file_put_contents($payloadPath, $payload);

        try {
            $exitCode = Artisan::call('opengrc:agent:policy:keygen', ['--out' => $keyPath]);
            $this->assertSame(0, $exitCode);
            $this->assertFileExists($keyPath);
            preg_match('/Policy public key \(base64\): ([A-Za-z0-9+\/=]+)/', Artisan::output(), $matches);
            $this->assertArrayHasKey(1, $matches, 'keygen output did not include the public key');
            $publicKey = base64_decode($matches[1], true);
            $this->assertNotFalse($publicKey);

            $this->artisan('opengrc:agent:policy:publish', [
                'file' => $payloadPath,
                '--private-key' => $keyPath,
            ])->assertSuccessful();

            $bundle = EndpointPolicyBundle::query()->sole();
            $this->assertSame('2026-12-31.1', $bundle->version);
            $this->assertSame(hash('sha256', $payload), $bundle->payload_sha256);

            $envelope = $bundle->envelope;
            $this->assertSame('opengrc.policy-bundle/v1', $envelope['schema']);
            $this->assertSame($payload, base64_decode($envelope['payload'], true));
            $this->assertTrue(sodium_crypto_sign_verify_detached(
                base64_decode($envelope['signature'], true),
                base64_decode($envelope['payload'], true),
                $publicKey,
            ));
        } finally {
            @unlink($keyPath);
            @unlink($payloadPath);
            @rmdir($dir);
        }
    }

    public function test_publish_rejects_unknown_check_types_and_duplicate_versions(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'opengrc-policy-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $keyPath = $dir.DIRECTORY_SEPARATOR.'policy.key';
        $payloadPath = $dir.DIRECTORY_SEPARATOR.'policy.json';
        file_put_contents($keyPath, base64_encode(random_bytes(32))."\n");
        @chmod($keyPath, 0600);

        try {
            file_put_contents($payloadPath, json_encode([
                'version' => 'bad-1',
                'checks' => [['id' => 'x', 'type' => 'run_shell', 'name' => 'whoami']],
            ]));
            $this->artisan('opengrc:agent:policy:publish', [
                'file' => $payloadPath,
                '--private-key' => $keyPath,
            ])->assertFailed();
            $this->assertDatabaseCount('endpoint_policy_bundles', 0);

            file_put_contents($payloadPath, json_encode([
                'version' => 'dup-1',
                'checks' => [['id' => 'forbid', 'type' => 'software_forbidden', 'name' => 'BadApp']],
            ]));
            $this->artisan('opengrc:agent:policy:publish', [
                'file' => $payloadPath,
                '--private-key' => $keyPath,
            ])->assertSuccessful();
            $this->artisan('opengrc:agent:policy:publish', [
                'file' => $payloadPath,
                '--private-key' => $keyPath,
            ])->assertFailed();
            $this->assertDatabaseCount('endpoint_policy_bundles', 1);
        } finally {
            @unlink($keyPath);
            @unlink($payloadPath);
            @rmdir($dir);
        }
    }
}
