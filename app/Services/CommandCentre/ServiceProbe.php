<?php

namespace App\Services\CommandCentre;

use App\Models\ServiceStatusSnapshot;
use App\Services\Connectivity\ApiConversationRecorder;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * Probes allowlisted service health endpoints without credentials.
 *
 * It uses a raw Guzzle client, not the Laravel HTTP facade, so monitoring
 * probes are not recorded as app-to-app business API conversations. URLs come
 * only from config/command_centre.php; TLS verification is on unless the
 * service explicitly opts out for a known self-signed internal endpoint.
 */
class ServiceProbe
{
    public function __construct(
        private readonly ApiConversationRecorder $recorder,
        private ?ClientInterface $client = null,
    ) {}

    /**
     * @return array<string, ServiceStatusSnapshot>
     */
    public function probeAll(): array
    {
        $services = config('command_centre.services', []);

        return is_array($services) ? $this->probeServices($services) : [];
    }

    public function probeOne(string $key): ?ServiceStatusSnapshot
    {
        $services = config('command_centre.services', []);
        $service = is_array($services) ? ($services[$key] ?? null) : null;

        if (! is_array($service)) {
            return null;
        }

        return $this->probeServices([$key => $service])[$key] ?? null;
    }

    /**
     * @param  array<string, mixed>  $services
     * @return array<string, ServiceStatusSnapshot>
     */
    private function probeServices(array $services): array
    {
        $timeout = max(1, (int) config('command_centre.probe.timeout', 3));
        $connectTimeout = max(1, (int) config('command_centre.probe.connect_timeout', 2));
        $client = $this->client ?? new Client([
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        /** @var array<string, int> $latencies */
        $latencies = [];
        /** @var array<string, PromiseInterface> $promises */
        $promises = [];

        foreach ($services as $key => $service) {
            if (! is_array($service)) {
                continue;
            }

            $url = $service['health_url'] ?? null;

            if (! is_string($url)
                || filter_var($url, FILTER_VALIDATE_URL) === false
                || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                continue;
            }

            $startedAt = hrtime(true);
            $promises[$key] = $client->requestAsync('GET', $url, [
                'http_errors' => false,
                'allow_redirects' => false,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'verify' => (bool) ($service['verify_tls'] ?? true),
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'OpenGRC-CommandCentre-Probe/1.0',
                ],
            ])->then(
                function ($response) use ($key, $startedAt, &$latencies) {
                    $latencies[$key] = max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));

                    return $response;
                },
                function ($reason) use ($key, $startedAt, &$latencies) {
                    $latencies[$key] = max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));

                    throw $reason instanceof Throwable ? $reason : new RuntimeException('Probe failed.');
                },
            );
        }

        $settled = $promises === [] ? [] : Utils::settle($promises)->wait();
        $results = [];
        $now = Carbon::now();

        foreach ($settled as $key => $result) {
            if (! is_string($key) || ! is_array($result) || ! isset($services[$key]) || ! is_array($services[$key])) {
                continue;
            }

            $service = $services[$key];
            $latency = $latencies[$key] ?? null;
            $httpStatus = null;
            $error = null;

            if (($result['state'] ?? null) === 'fulfilled') {
                $response = $result['value'] ?? null;
                $httpStatus = is_object($response) && method_exists($response, 'getStatusCode')
                    ? (int) $response->getStatusCode()
                    : null;
                $expected = array_values(array_map('intval', (array) ($service['expected_statuses'] ?? [200])));
                $status = $httpStatus !== null && in_array($httpStatus, $expected, true)
                    ? 'healthy'
                    : ($httpStatus !== null && $httpStatus >= 500 ? 'down' : 'degraded');
                if ($status !== 'healthy') {
                    $error = __('command_centre.probe.unexpected_status', [
                        'status' => $httpStatus ?? 'none',
                        'expected' => implode('/', $expected),
                    ]);
                }
            } else {
                $reason = $result['reason'] ?? null;
                $message = $reason instanceof Throwable ? $reason->getMessage() : 'Connection failed';
                $status = 'down';
                $error = $this->recorder->sanitizeError($message !== '' ? $message : 'Connection failed');
            }

            $snapshot = ServiceStatusSnapshot::query()->updateOrCreate(
                ['service_key' => $key],
                [
                    'status' => $status,
                    'http_status' => $httpStatus,
                    'latency_ms' => $latency,
                    'error_message' => $error,
                    'checked_at' => $now,
                ],
            );

            $results[$key] = $snapshot;
        }

        return $results;
    }
}
