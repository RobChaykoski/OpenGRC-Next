<?php

namespace App\Services\Secrets;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Issues short-lived, single-use, path-scoped OpenBao read tokens after an
 * OpenGRC approval. The broker has no secret-read capability itself: it can
 * only create/delete `checkout-*` policies and mint tokens that carry one of
 * them. It never stores or returns the secret value to OpenGRC.
 */
class OpenBaoCheckoutBroker
{
    public function __construct(protected OpenBaoClient $client) {}

    public function configured(): bool
    {
        return $this->baseUrl() !== null && $this->token() !== null;
    }

    /**
     * @return array{mount: string, path: string, data_path: string}
     */
    public function targetForReference(string $reference): array
    {
        $parsed = $this->client->parseReference(trim($reference));

        if ($parsed === null) {
            throw new RuntimeException('The secret reference must use the openbao:// scheme.');
        }

        if ($parsed['mount'] !== (string) config('services.openbao.kv_mount', 'secret')) {
            throw new RuntimeException('Manual checkout is only allowed on the configured KV mount.');
        }

        $path = $parsed['path'];

        if (! preg_match('/^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/', $path)
            || ! str_starts_with($path, 'opengrc/')) {
            throw new RuntimeException('Manual checkout is only allowed under the opengrc/ prefix.');
        }

        return [
            'mount' => $parsed['mount'],
            'path' => $path,
            'data_path' => $parsed['mount'].'/data/'.$path,
        ];
    }

    /**
     * @return array{token: string, accessor: string|null, policy_name: string, expires_at: CarbonInterface, data_path: string}
     */
    public function issue(string $reference, int $ttlMinutes): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('OpenBao checkout broker is not configured. Set OPENBAO_CHECKOUT_TOKEN.');
        }

        $target = $this->targetForReference($reference);
        $ttlMinutes = max(1, $ttlMinutes);
        $policyName = 'checkout-'.Str::lower(Str::random(12));
        $policy = sprintf(
            "path \"%s\" {\n  capabilities = [\"read\"]\n}\n",
            $target['data_path'],
        );

        $this->client()->put($this->url('/sys/policies/acl/'.rawurlencode($policyName)), ['policy' => $policy])
            ->throw();

        try {
            $response = $this->client()->post($this->url('/auth/token/create/openbao-checkout'), [
                'policies' => [$policyName],
                'no_default_policy' => true,
                'ttl' => $ttlMinutes.'m',
                'explicit_max_ttl' => $ttlMinutes.'m',
                'num_uses' => 1,
                'renewable' => false,
            ]);
            $response->throw();
        } catch (\Throwable $exception) {
            try {
                $this->client()->delete($this->url('/sys/policies/acl/'.rawurlencode($policyName)));
            } catch (\Throwable) {
                // Best-effort cleanup; an unused policy grants nothing without a token.
            }

            throw new RuntimeException('OpenBao checkout token issuance failed.');
        }

        $payload = $response->json();
        $auth = is_array($payload) && is_array($payload['auth'] ?? null) ? $payload['auth'] : [];
        $token = $auth['client_token'] ?? null;
        $accessor = $auth['accessor'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('OpenBao did not return a checkout token.');
        }

        return [
            'token' => $token,
            'accessor' => is_string($accessor) && $accessor !== '' ? $accessor : null,
            'policy_name' => $policyName,
            'expires_at' => now()->addMinutes($ttlMinutes),
            'data_path' => $target['data_path'],
        ];
    }

    protected function client(): PendingRequest
    {
        $baseUrl = $this->baseUrl();
        $token = $this->token();

        if ($baseUrl === null || $token === null) {
            throw new RuntimeException('OpenBao checkout broker is not configured. Set OPENBAO_CHECKOUT_TOKEN.');
        }

        return Http::withHeaders(['X-Vault-Token' => $token])
            ->acceptJson()
            ->timeout(max(1, min(120, (int) config('services.openbao.timeout', 15))))
            ->connectTimeout(5);
    }

    protected function url(string $path): string
    {
        return ($this->baseUrl() ?? '').'/v1/'.ltrim($path, '/');
    }

    protected function baseUrl(): ?string
    {
        $value = config('services.openbao.base_url');

        return is_string($value) && trim($value) !== '' ? rtrim(trim($value), '/') : null;
    }

    protected function token(): ?string
    {
        $value = config('services.openbao.checkout_token');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
