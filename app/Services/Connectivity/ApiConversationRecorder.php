<?php

namespace App\Services\Connectivity;

use App\Models\ApiConversationEvent;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Records metadata-only app-to-app API conversations.
 *
 * Outbound calls are captured from Laravel's HTTP client events; inbound calls
 * are captured by the API middleware. Only safe metadata is stored: source and
 * target app names, method, sanitised path, status, latency and an error
 * summary with credentials/query strings removed. Never store headers, bodies,
 * cookies, tokens or query parameters.
 */
class ApiConversationRecorder
{
    private const MAX_PENDING = 500;

    /** @var array<string, array{started_ns: int, source: string, target: string, method: string, path: string, host: string|null}> */
    private array $pending = [];

    /** @var array<string, string> */
    private const TARGET_LABELS = [
        'openbao' => 'OpenBao',
        'authentik' => 'Authentik',
        'openmetadata' => 'OpenMetadata',
        'wazuh' => 'Wazuh',
        'patchmon' => 'PatchMon',
        'gophish' => 'GoPhish',
        'forgejo' => 'Forgejo',
        'opnsense' => 'OPNsense',
        'opengrc' => 'OpenGRC',
        'scanopy' => 'Scanopy',
        'github' => 'GitHub',
        'forgejo.swocts.com' => 'Forgejo',
    ];

    public function enabled(): bool
    {
        if (! config('services.api_conversations.enabled', true)) {
            return false;
        }

        if (app()->runningUnitTests() && ! config('services.api_conversations.capture_in_tests', false)) {
            return false;
        }

        return true;
    }

    public function requestSent(ClientRequest $request): void
    {
        if (! $this->enabled()) {
            return;
        }

        if (count($this->pending) >= self::MAX_PENDING) {
            array_shift($this->pending);
        }

        $url = $request->url();
        $key = $this->pendingKey($request->method(), $url);

        $this->pending[$key] = [
            'started_ns' => hrtime(true),
            'source' => 'OpenGRC',
            'target' => $this->targetForUrl($url),
            'method' => strtoupper($request->method()),
            'path' => $this->sanitizePath($url),
            'host' => $this->hostFromUrl($url),
        ];
    }

    public function responseReceived(ClientRequest $request, int $statusCode): void
    {
        if (! $this->enabled()) {
            return;
        }

        $key = $this->pendingKey($request->method(), $request->url());
        $pending = $this->pullPending($key, $request);

        $this->store([
            'direction' => 'outbound',
            'source_app' => $pending['source'],
            'target_app' => $pending['target'],
            'method' => $pending['method'],
            'path' => $pending['path'],
            'host' => $pending['host'],
            'status_code' => $statusCode,
            'latency_ms' => $pending['latency_ms'],
            'success' => $statusCode >= 200 && $statusCode < 400,
            'error_class' => null,
            'error_message' => null,
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function connectionFailed(ClientRequest $request, Throwable $exception): void
    {
        if (! $this->enabled()) {
            return;
        }

        $key = $this->pendingKey($request->method(), $request->url());
        $pending = $this->pullPending($key, $request);

        $this->store([
            'direction' => 'outbound',
            'source_app' => $pending['source'],
            'target_app' => $pending['target'],
            'method' => $pending['method'],
            'path' => $pending['path'],
            'host' => $pending['host'],
            'status_code' => null,
            'latency_ms' => $pending['latency_ms'],
            'success' => false,
            'error_class' => class_basename($exception),
            'error_message' => $this->sanitizeError($exception->getMessage()),
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function inbound(Request $request, int $statusCode, int $latencyMs): void
    {
        if (! $this->enabled()) {
            return;
        }

        $token = $request->user()?->currentAccessToken();
        $caller = $token instanceof PersonalAccessToken ? $token->name : null;

        if (! is_string($caller) || trim($caller) === '') {
            $caller = 'api-client';
        }

        $this->store([
            'direction' => 'inbound',
            'source_app' => mb_substr(trim($caller), 0, 64),
            'target_app' => 'OpenGRC',
            'method' => strtoupper($request->method()),
            'path' => $this->inboundPath($request),
            'host' => mb_substr((string) $request->getHost(), 0, 255),
            'status_code' => $statusCode,
            'latency_ms' => max(0, $latencyMs),
            'success' => $statusCode < 500,
            'error_class' => $statusCode >= 400 ? 'Http'.$statusCode : null,
            'error_message' => null,
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{source: string, target: string, method: string, path: string, host: string|null, latency_ms: int|null}
     */
    private function pullPending(string $key, ClientRequest $request): array
    {
        if (isset($this->pending[$key])) {
            $pending = $this->pending[$key];
            unset($this->pending[$key]);

            return [
                'source' => $pending['source'],
                'target' => $pending['target'],
                'method' => $pending['method'],
                'path' => $pending['path'],
                'host' => $pending['host'],
                'latency_ms' => max(0, (int) round((hrtime(true) - $pending['started_ns']) / 1_000_000)),
            ];
        }

        $url = $request->url();

        return [
            'source' => 'OpenGRC',
            'target' => $this->targetForUrl($url),
            'method' => strtoupper($request->method()),
            'path' => $this->sanitizePath($url),
            'host' => $this->hostFromUrl($url),
            'latency_ms' => null,
        ];
    }

    private function pendingKey(string $method, string $url): string
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        $port = is_array($parts) && isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = is_array($parts) ? ($parts['path'] ?? '/') : '/';

        return strtoupper($method).'|'.$scheme.'://'.$host.$port.$path;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(array $attributes): void
    {
        try {
            static $hasTable = null;
            $hasTable ??= Schema::hasTable('api_conversation_events');

            if (! $hasTable) {
                return;
            }

            ApiConversationEvent::create($attributes);
        } catch (Throwable) {
            // Monitoring must never break the API call or the request it observes.
        }
    }

    public function targetForUrl(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $port = parse_url($url, PHP_URL_PORT);

        if ($host === '') {
            return 'unknown';
        }

        $configured = [
            'openbao' => config('services.openbao.base_url'),
            'authentik' => config('services.authentik.base_url'),
        ];

        foreach ($configured as $label => $baseUrl) {
            $configuredHost = is_string($baseUrl) ? strtolower((string) parse_url($baseUrl, PHP_URL_HOST)) : '';

            if ($configuredHost !== '' && $configuredHost === $host) {
                return self::TARGET_LABELS[$label] ?? ucfirst($label);
            }
        }

        $namedHosts = [
            'auth.swocts.com' => 'Authentik',
            'git.swocts.com' => 'Forgejo',
            'gophish.swocts.com' => 'GoPhish',
            'openmetadata.swocts.com' => 'OpenMetadata',
            'openbao.swocts.com' => 'OpenBao',
            'health.swocts.com' => 'Grafana',
            'opengrc.swocts.com' => 'OpenGRC',
            'patchmon.swocts.com' => 'PatchMon',
            'scanopy.swocts.com' => 'Scanopy',
            'reporting.swocts.com' => 'Reporting',
            'homepage.swocts.com' => 'Homepage',
            'homepage-api.swocts.com' => 'Homepage',
            'nginx-proxy-manager.swocts.com' => 'Nginx Proxy Manager',
            'opnsense.swocts.com' => 'OPNsense',
            'opnsense-api.swocts.com' => 'OPNsense',
            'wazuh-ui.swocts.com' => 'Wazuh',
            'vault.swocts.com' => 'Vaultwarden',
        ];

        if (isset($namedHosts[$host])) {
            return $namedHosts[$host];
        }

        foreach (self::TARGET_LABELS as $needle => $label) {
            if ($host === $needle || str_starts_with($host, $needle.'.') || str_starts_with($host, $needle.'-')) {
                return $label;
            }
        }

        if ($host === '172.16.16.5' || ($port === 55000 && str_starts_with($host, '172.16.16.'))) {
            return 'Wazuh';
        }

        $ipLabels = [
            '172.16.16.26' => 'PatchMon',
            '172.16.16.89' => 'OpenMetadata',
            '172.16.16.90' => 'OpenBao',
            '172.16.16.16' => 'OPNsense',
            '172.16.16.11' => 'Nginx Proxy Manager',
            '172.16.16.88' => 'OpenGRC',
        ];

        if (isset($ipLabels[$host])) {
            return $ipLabels[$host];
        }

        if ($host === '172.16.16.41' && $port === 9000) {
            return 'Authentik';
        }

        if ($host === '172.16.16.41' && $port === 3333) {
            return 'GoPhish';
        }

        if ($host === '172.16.16.8' && $port === 3000) {
            return 'Forgejo';
        }

        if ($host === '172.16.16.97' && $port === 60072) {
            return 'Scanopy';
        }

        return mb_substr($host, 0, 64);
    }

    public function sanitizePath(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return '/';
        }

        $path = '/'.ltrim($path, '/');
        $path = (string) preg_replace('#/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}#i', '/{id}', $path);
        $path = (string) preg_replace('#/\d+(?=/|$)#', '/{id}', $path);

        return mb_substr($path, 0, 512);
    }

    public function sanitizeError(string $message): string
    {
        $message = (string) preg_replace('#(https?://)[^/@\s]+@#i', '$1[redacted]@', $message);
        $message = (string) preg_replace('/[?&][^\s]+/', '', $message);
        $message = (string) preg_replace('/\s+/', ' ', trim($message));

        return mb_substr($message, 0, 480);
    }

    private function hostFromUrl(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        if (! is_string($host) || $host === '') {
            return null;
        }

        return mb_substr($port ? "{$host}:{$port}" : $host, 0, 255);
    }

    private function inboundPath(Request $request): string
    {
        $route = $request->route();
        $uri = $route?->uri();

        if (is_string($uri) && $uri !== '') {
            return mb_substr('/'.ltrim($uri, '/'), 0, 512);
        }

        return $this->sanitizePath('/'.ltrim($request->path(), '/'));
    }
}
