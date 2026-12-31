<?php

namespace App\Services\Endpoint;

use App\Exceptions\EndpointCredentialException;
use App\Models\EndpointAgentCredential;
use App\Models\EndpointAgentNonce;
use App\Models\EndpointDevice;
use App\Models\EndpointEnrollmentToken;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EndpointCredentialService
{
    private const ED25519_PUBLIC_KEY_BYTES = 32;

    private const ED25519_SIGNATURE_BYTES = 64;

    private const MLDSA65_PUBLIC_KEY_BYTES = 1952;

    private const MLDSA65_SIGNATURE_BYTES = 3309;

    public function __construct(private readonly MlDsa65Verifier $mlDsaVerifier) {}

    public function hashToken(string $token): string
    {
        $pepper = (string) (config('endpoint_agent.token_pepper') ?: config('app.key'));

        return hash_hmac('sha256', $token, $pepper);
    }

    /**
     * @return array{token: EndpointEnrollmentToken, plain: string}
     */
    public function issueEnrollmentToken(User $actor, string $clientId, string $assetIdentifier, ?int $ttlMinutes = null): array
    {
        $clientId = trim($clientId);
        $asset = $this->normalizeAsset($assetIdentifier);
        if ($clientId === '' || $asset === '') {
            throw new InvalidArgumentException('client_id and asset_identifier are required');
        }

        $minutes = $ttlMinutes ?? (int) config('endpoint_agent.enrollment_token_ttl_minutes', 15);
        $minutes = max(1, min(15, $minutes));
        $plain = $this->randomToken('ogr_enroll_');
        $expires = Carbon::now()->addMinutes($minutes);

        $token = EndpointEnrollmentToken::create([
            'client_id' => $clientId,
            'asset_identifier' => $asset,
            'token_hash' => $this->hashToken($plain),
            'expires_at' => $expires,
            'created_by' => $actor->getKey(),
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    /**
     * @param  array{hostname?: string|null, os?: string|null, os_version?: string|null, arch?: string|null, ed25519_public_key: string, mldsa65_public_key: string, alg: string}  $attributes
     * @return array{device: EndpointDevice, credential: EndpointAgentCredential, plain: string, expires_at: Carbon}
     */
    public function enroll(string $enrollmentToken, string $assetIdentifier, array $attributes): array
    {
        $tokenHash = $this->hashToken(trim($enrollmentToken));
        $asset = $this->normalizeAsset($assetIdentifier);
        if ($asset === '') {
            throw new EndpointCredentialException(422, 'Enrollment failed.');
        }

        $alg = trim((string) ($attributes['alg'] ?? ''));
        if ($alg !== (string) config('endpoint_agent.algorithm')) {
            throw new EndpointCredentialException(422, 'Enrollment failed.');
        }

        $edKey = $this->decodeBase64($attributes['ed25519_public_key'] ?? '', self::ED25519_PUBLIC_KEY_BYTES);
        $mlKey = $this->decodeBase64($attributes['mldsa65_public_key'] ?? '', self::MLDSA65_PUBLIC_KEY_BYTES);
        if ($edKey === null || $mlKey === null) {
            throw new EndpointCredentialException(422, 'Enrollment failed.');
        }

        return DB::transaction(function () use ($tokenHash, $asset, $attributes, $alg, $edKey, $mlKey): array {
            $token = EndpointEnrollmentToken::query()->where('token_hash', $tokenHash)->lockForUpdate()->first();
            if (! $token instanceof EndpointEnrollmentToken
                || $token->used_at !== null
                || $token->expires_at === null
                || Carbon::now()->gte($token->expires_at)
                || $token->asset_identifier !== $asset) {
                throw new EndpointCredentialException(422, 'Enrollment failed.');
            }

            $claimed = EndpointEnrollmentToken::query()
                ->whereKey($token->getKey())
                ->whereNull('used_at')
                ->update(['used_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            if ($claimed !== 1) {
                throw new EndpointCredentialException(422, 'Enrollment failed.');
            }

            $existing = EndpointDevice::query()
                ->where('client_id', $token->client_id)
                ->where('asset_identifier', $asset)
                ->where('status', EndpointDevice::STATUS_ACTIVE)
                ->get();
            foreach ($existing as $old) {
                $this->revokeDeviceInternal($old, 'replaced by re-enrollment');
            }

            $device = EndpointDevice::create([
                'client_id' => $token->client_id,
                'asset_identifier' => $asset,
                'hostname' => $this->nullableString($attributes['hostname'] ?? null, 255),
                'os' => $this->nullableString($attributes['os'] ?? null, 64),
                'os_version' => $this->nullableString($attributes['os_version'] ?? null, 128),
                'arch' => $this->nullableString($attributes['arch'] ?? null, 32),
                'alg' => $alg,
                'ed25519_public_key' => base64_encode($edKey),
                'mldsa65_public_key' => base64_encode($mlKey),
                'status' => EndpointDevice::STATUS_ACTIVE,
                'enrolled_at' => Carbon::now(),
            ]);

            $issued = $this->issueCredentialInternal($device, null);

            return [
                'device' => $device,
                'credential' => $issued['credential'],
                'plain' => $issued['plain'],
                'expires_at' => $issued['expires_at'],
            ];
        });
    }

    /**
     * @return array{device: EndpointDevice, credential: EndpointAgentCredential}|null
     */
    public function authenticate(string $bearerToken): ?array
    {
        $bearerToken = trim($bearerToken);
        if ($bearerToken === '' || strlen($bearerToken) > 256) {
            return null;
        }

        $credential = EndpointAgentCredential::query()
            ->with('device')
            ->where('token_hash', $this->hashToken($bearerToken))
            ->first();

        if (! $credential instanceof EndpointAgentCredential || ! $credential->isUsable()) {
            return null;
        }
        $device = $credential->device;
        if (! $device instanceof EndpointDevice || ! $device->isActive()) {
            return null;
        }

        $now = Carbon::now();
        if ($credential->last_used_at === null || $credential->last_used_at->lt($now->copy()->subSeconds(60))) {
            $credential->timestamps = false;
            $credential->forceFill(['last_used_at' => $now])->saveQuietly();
            $credential->timestamps = true;
        }
        if ($device->last_seen_at === null || $device->last_seen_at->lt($now->copy()->subSeconds(60))) {
            $device->timestamps = false;
            $device->forceFill(['last_seen_at' => $now])->saveQuietly();
            $device->timestamps = true;
        }

        return ['device' => $device, 'credential' => $credential];
    }

    /**
     * @return array{nonce: string, expires_at: Carbon}
     */
    public function issueChallenge(EndpointDevice $device, EndpointAgentCredential $credential): array
    {
        $now = Carbon::now();
        $minutes = max(1, (int) config('endpoint_agent.renewal_nonce_ttl_minutes', 5));
        $nonce = $this->randomToken('', 32);
        $expires = $now->copy()->addMinutes($minutes);

        EndpointAgentNonce::create([
            'endpoint_device_id' => $device->getKey(),
            'endpoint_agent_credential_id' => $credential->getKey(),
            'nonce_hash' => $this->hashToken($nonce),
            'expires_at' => $expires,
        ]);

        return ['nonce' => $nonce, 'expires_at' => $expires];
    }

    /**
     * @return array{credential: EndpointAgentCredential, plain: string, expires_at: Carbon}
     */
    public function renew(
        EndpointDevice $device,
        EndpointAgentCredential $credential,
        string $nonce,
        string $ed25519Signature,
        string $mldsa65Signature,
    ): array {
        $message = self::renewalMessage((int) $device->getKey(), $nonce);
        $edSig = $this->decodeBase64($ed25519Signature, self::ED25519_SIGNATURE_BYTES);
        $mlSig = $this->decodeBase64($mldsa65Signature, self::MLDSA65_SIGNATURE_BYTES);
        $edPublic = base64_decode((string) $device->ed25519_public_key, true);
        if ($edSig === null || $mlSig === null || $edPublic === false
            || strlen($edPublic) !== self::ED25519_PUBLIC_KEY_BYTES) {
            throw new EndpointCredentialException(401, 'Credential renewal failed.');
        }

        $edOk = false;
        try {
            $edOk = sodium_crypto_sign_verify_detached($edSig, $message, $edPublic);
        } catch (\Throwable) {
            $edOk = false;
        }
        if (! $edOk) {
            throw new EndpointCredentialException(401, 'Credential renewal failed.');
        }
        if (! $this->mlDsaVerifier->verify((string) $device->mldsa65_public_key, $message, $mldsa65Signature)) {
            throw new EndpointCredentialException(401, 'Credential renewal failed.');
        }

        $nonceHash = $this->hashToken($nonce);

        return DB::transaction(function () use ($device, $credential, $nonceHash): array {
            $nonceRow = EndpointAgentNonce::query()
                ->where('endpoint_device_id', $device->getKey())
                ->where('endpoint_agent_credential_id', $credential->getKey())
                ->where('nonce_hash', $nonceHash)
                ->lockForUpdate()
                ->first();

            if (! $nonceRow instanceof EndpointAgentNonce
                || $nonceRow->used_at !== null
                || $nonceRow->expires_at === null
                || Carbon::now()->gte($nonceRow->expires_at)) {
                throw new EndpointCredentialException(401, 'Credential renewal failed.');
            }

            $consumed = EndpointAgentNonce::query()
                ->whereKey($nonceRow->getKey())
                ->whereNull('used_at')
                ->update(['used_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            if ($consumed !== 1) {
                throw new EndpointCredentialException(401, 'Credential renewal failed.');
            }

            $freshCredential = $credential->fresh();
            if (! $freshCredential instanceof EndpointAgentCredential || ! $freshCredential->isUsable()) {
                throw new EndpointCredentialException(401, 'Credential renewal failed.');
            }

            $freshCredential->forceFill(['revoked_at' => Carbon::now()])->save();
            $issued = $this->issueCredentialInternal($device, (int) $freshCredential->getKey());

            return [
                'credential' => $issued['credential'],
                'plain' => $issued['plain'],
                'expires_at' => $issued['expires_at'],
            ];
        });
    }

    public function revokeDevice(EndpointDevice $device, string $reason): EndpointDevice
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A revocation reason is required.');
        }

        return DB::transaction(function () use ($device, $reason): EndpointDevice {
            $locked = EndpointDevice::query()->whereKey($device->getKey())->lockForUpdate()->first();
            if (! $locked instanceof EndpointDevice) {
                throw new EndpointCredentialException(404, 'Endpoint device not found.');
            }
            $this->revokeDeviceInternal($locked, $reason);

            return $locked->fresh() ?? $locked;
        });
    }

    public static function renewalMessage(int $deviceId, string $nonce): string
    {
        return "opengrc.agent.renew/v1\n".$deviceId."\n".$nonce;
    }

    /**
     * @return array{credential: EndpointAgentCredential, plain: string, expires_at: Carbon}
     */
    private function issueCredentialInternal(EndpointDevice $device, ?int $rotatedFromId): array
    {
        $plain = $this->randomToken('ogr_agent_');
        $hours = max(1, (int) config('endpoint_agent.access_token_ttl_hours', 24));
        $expires = Carbon::now()->addHours($hours);
        $abilities = array_values(array_map('strval', (array) config('endpoint_agent.abilities', [])));

        $credential = EndpointAgentCredential::create([
            'endpoint_device_id' => $device->getKey(),
            'token_hash' => $this->hashToken($plain),
            'abilities' => $abilities,
            'expires_at' => $expires,
            'rotated_from_id' => $rotatedFromId,
        ]);

        return ['credential' => $credential, 'plain' => $plain, 'expires_at' => $expires];
    }

    private function revokeDeviceInternal(EndpointDevice $device, string $reason): void
    {
        $now = Carbon::now();
        $device->forceFill([
            'status' => EndpointDevice::STATUS_REVOKED,
            'revoked_at' => $device->revoked_at ?? $now,
            'revoke_reason' => mb_substr($reason, 0, 255),
        ])->save();

        $credentials = EndpointAgentCredential::query()
            ->where('endpoint_device_id', $device->getKey())
            ->whereNull('revoked_at')
            ->get();
        foreach ($credentials as $credential) {
            $credential->forceFill(['revoked_at' => $now])->save();
        }

        $openJobs = EndpointUpdateJob::query()
            ->where('client_id', $device->client_id)
            ->where('asset_identifier', $device->asset_identifier)
            ->whereIn('status', [
                EndpointUpdateJob::STATUS_PENDING_APPROVAL,
                EndpointUpdateJob::STATUS_APPROVED,
                EndpointUpdateJob::STATUS_DISPATCHED,
            ])
            ->get();
        foreach ($openJobs as $job) {
            $job->forceFill([
                'status' => EndpointUpdateJob::STATUS_CANCELLED,
                'finished_at' => $now,
                'decision_note' => mb_substr('Device revoked: '.$reason, 0, 1000),
            ])->save();
        }
    }

    private function randomToken(string $prefix, int $bytes = 32): string
    {
        return $prefix.rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function decodeBase64(string $value, int $expectedBytes): ?string
    {
        $decoded = base64_decode(trim($value), true);
        if ($decoded === false || strlen($decoded) !== $expectedBytes) {
            return null;
        }

        return $decoded;
    }

    private function normalizeAsset(string $assetIdentifier): string
    {
        return strtolower(trim($assetIdentifier));
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $max);
    }
}
