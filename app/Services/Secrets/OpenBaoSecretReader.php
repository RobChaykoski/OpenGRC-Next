<?php

namespace App\Services\Secrets;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Runtime reader for connector credentials stored in OpenBao KV v2.
 *
 * This is deliberately separate from OpenBaoClient: the metadata reader token
 * used by the identity register has no data-path capability. Evidence source
 * reads use their own token (OPENBAO_SECRETS_TOKEN) scoped to the specific
 * secret data paths, and only references under the opengrc/ prefix are
 * accepted. Values are returned to the caller only; they are never logged,
 * rendered or persisted.
 */
class OpenBaoSecretReader
{
    public const ALLOWED_PREFIX = 'opengrc';

    public function __construct(protected OpenBaoClient $references) {}

    public function configured(): bool
    {
        return $this->baseUrl() !== null && $this->token() !== null;
    }

    /**
     * Read the current KV v2 version at an openbao:// reference.
     *
     * @return array<string, string>
     */
    public function read(string $reference): array
    {
        $parsed = $this->references->parseReference(trim($reference));

        if ($parsed === null) {
            throw new RuntimeException('The secret reference must use the openbao:// scheme.');
        }

        $path = $parsed['path'];

        if (! $this->allowedPath($path)) {
            throw new RuntimeException(
                'The secret reference is outside the allowed OpenBao prefix ('.self::ALLOWED_PREFIX.'/).'
            );
        }

        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
        $response = $this->client()
            ->get('/v1/'.rawurlencode($parsed['mount']).'/data/'.$encodedPath);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'OpenBao returned HTTP %d while reading secret reference %s.',
                $response->status(),
                $reference
            ));
        }

        $payload = $response->json();
        $data = is_array($payload) ? ($payload['data']['data'] ?? null) : null;

        if (! is_array($data)) {
            throw new RuntimeException('OpenBao returned an invalid secret payload.');
        }

        $values = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    protected function allowedPath(string $path): bool
    {
        if (! preg_match('/^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/', $path)) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return str_starts_with($path, self::ALLOWED_PREFIX.'/');
    }

    protected function client(): PendingRequest
    {
        $baseUrl = $this->baseUrl();
        $token = $this->token();

        if ($baseUrl === null || $token === null) {
            throw new RuntimeException(
                'OpenBao secret reading is not configured. Set OPENBAO_URL and OPENBAO_SECRETS_TOKEN.'
            );
        }

        return Http::grcReadOnly($baseUrl)
            ->withHeaders(['X-Vault-Token' => $token])
            ->acceptJson()
            ->timeout(max(1, min(120, (int) config('services.openbao.timeout', 15))))
            ->connectTimeout(5);
    }

    protected function baseUrl(): ?string
    {
        $value = config('services.openbao.base_url');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return rtrim(trim($value), '/');
    }

    protected function token(): ?string
    {
        $value = config('services.openbao.secrets_token');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
