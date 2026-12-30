<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AssetPostureApiTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function checksum_verified_backup_and_rotation_posture_updates_the_asset(): void
    {
        $asset = Asset::factory()->create(['asset_tag' => 'DEV-01', 'name' => 'Device One']);
        $token = $this->token(['asset.posture.write']);

        $payload = [
            'posted_at' => '2026-12-30T01:02:03Z',
            'backup' => [
                'target' => 'restic-longbox',
                'schedule' => 'daily 05:30 UTC',
                'retention_days' => 14,
                'last_backup_at' => '2026-12-30T05:30:00Z',
                'last_restore_test_at' => '2026-12-28T06:30:00Z',
                'status' => 'ok',
                'checksum_sha256' => str_repeat('a', 64),
            ],
            'rotation' => [
                'rotation_days' => 90,
                'last_rotated_at' => '2026-12-01',
            ],
        ];
        $body = $payload + ['sha256' => $this->canonicalSha256($payload)];

        $this->withToken($token)
            ->postJson('/api/v1/assets/'.$asset->getKey().'/posture', $body)
            ->assertOk()
            ->assertJsonPath('checksum_verified', true)
            ->assertJsonPath('backup_status', 'ok')
            ->assertJsonPath('next_rotation_at', '2027-03-01');

        $asset->refresh();
        $this->assertSame('restic-longbox', $asset->backup_target);
        $this->assertSame(14, $asset->backup_retention_days);
        $this->assertSame('ok', $asset->backup_status);
        $this->assertSame(str_repeat('a', 64), $asset->backup_checksum_sha256);
        $this->assertSame(90, $asset->rotation_days);
        $this->assertSame('2027-03-01', $asset->next_rotation_at?->toDateString());
        $this->assertSame('2026-12-30', $asset->last_audit_date?->toDateString());
    }

    #[Test]
    public function bad_or_missing_scope_and_bad_checksum_are_rejected(): void
    {
        $asset = Asset::factory()->create(['asset_tag' => 'DEV-02', 'name' => 'Device Two']);
        $goodToken = $this->token(['asset.posture.write']);
        $badToken = $this->token(['evidence.write']);

        $payload = [
            'posted_at' => '2026-12-30T01:02:03Z',
            'backup' => ['status' => 'failed'],
            'rotation' => null,
        ];

        $this->withToken($badToken)
            ->postJson('/api/v1/assets/'.$asset->getKey().'/posture', $payload + ['sha256' => $this->canonicalSha256($payload)])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $tampered = $payload;
        $tampered['backup']['status'] = 'ok';
        $this->withToken($goodToken)
            ->postJson('/api/v1/assets/'.$asset->getKey().'/posture', $tampered + ['sha256' => $this->canonicalSha256($payload)])
            ->assertStatus(422);

        $this->app['auth']->forgetGuards();

        $invalidChecksum = $payload;
        $invalidChecksum['backup']['checksum_sha256'] = 'not-a-sha256';
        $this->withToken($goodToken)
            ->postJson('/api/v1/assets/'.$asset->getKey().'/posture', $invalidChecksum + ['sha256' => $this->canonicalSha256($invalidChecksum)])
            ->assertStatus(422);

        $this->assertNull($asset->refresh()->backup_status);
    }

    /**
     * @param  array<int, string>  $abilities
     */
    private function token(array $abilities): string
    {
        $user = User::factory()->create(['role' => UserRole::Editor]);
        $token = $user->createToken('posture-test', $abilities);
        $token->accessToken->forceFill(['client_id' => 'device-posture'])->save();

        return $token->plainTextToken;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalSha256(array $payload): string
    {
        $sort = function (mixed &$value) use (&$sort): void {
            if (! is_array($value)) {
                return;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as &$child) {
                $sort($child);
            }
        };
        $sort($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
