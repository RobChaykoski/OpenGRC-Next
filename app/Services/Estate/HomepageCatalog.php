<?php

namespace App\Services\Estate;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read the Homepage operations portal's scoped machine API for status and
 * catalog counts. The bearer token is never returned to callers, rendered,
 * logged or cached; only aggregate counts and a safe reachability state leave
 * this service.
 */
final class HomepageCatalog
{
    /**
     * @return array{
     *     configured: bool,
     *     reachable: bool,
     *     status: string,
     *     version: string|null,
     *     categories: int|null,
     *     services: int|null,
     *     links: int|null,
     *     error: string|null
     * }
     */
    public function summary(): array
    {
        $baseUrl = rtrim((string) config('services.homepage.base_url', ''), '/');
        $token = trim((string) config('services.homepage.token', ''));

        if ($baseUrl === '' || $token === '') {
            return [
                'configured' => false,
                'reachable' => false,
                'status' => 'not_connected',
                'version' => null,
                'categories' => null,
                'services' => null,
                'links' => null,
                'error' => null,
            ];
        }

        $cacheKey = 'estate:homepage:'.hash('sha256', $baseUrl.'|'.$token);

        if (Cache::has($cacheKey.':unreachable')) {
            return [
                'configured' => true,
                'reachable' => false,
                'status' => 'unreachable',
                'version' => null,
                'categories' => null,
                'services' => null,
                'links' => null,
                'error' => null,
            ];
        }

        try {
            /** @var array<string, mixed> $data */
            $data = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($baseUrl, $token): array {
                $response = Http::withToken($token)
                    ->withHeaders(['User-Agent' => 'OpenGRC homepage-catalog'])
                    ->acceptJson()
                    ->timeout(max(1, (int) config('services.homepage.timeout', 5)))
                    ->get($baseUrl.'/api/v1/homepage/status');

                if (! $response->successful()) {
                    throw new \RuntimeException('Homepage API returned HTTP '.$response->status());
                }

                $payload = $response->json();

                if (! is_array($payload)) {
                    throw new \RuntimeException('Homepage API returned an invalid payload');
                }

                return [
                    'reachable' => true,
                    'status' => 'ok',
                    'version' => is_string($payload['version'] ?? null) ? $payload['version'] : null,
                    'categories' => is_numeric($payload['categories'] ?? null) ? (int) $payload['categories'] : null,
                    'services' => is_numeric($payload['services'] ?? null) ? (int) $payload['services'] : null,
                    'links' => is_numeric($payload['links'] ?? null) ? (int) $payload['links'] : null,
                ];
            });
        } catch (Throwable) {
            $data = [
                'reachable' => false,
                'status' => 'unreachable',
                'version' => null,
                'categories' => null,
                'services' => null,
                'links' => null,
            ];
            // Cache a short failure window so page renders do not hammer a
            // down API; use a separate key so a later success replaces it.
            Cache::put($cacheKey.':unreachable', true, now()->addSeconds(30));
        }

        return [
            'configured' => true,
            'reachable' => (bool) ($data['reachable'] ?? false),
            'status' => (string) ($data['status'] ?? 'unknown'),
            'version' => is_string($data['version'] ?? null) ? $data['version'] : null,
            'categories' => is_numeric($data['categories'] ?? null) ? (int) $data['categories'] : null,
            'services' => is_numeric($data['services'] ?? null) ? (int) $data['services'] : null,
            'links' => is_numeric($data['links'] ?? null) ? (int) $data['links'] : null,
            'error' => null,
        ];
    }
}
