<?php

namespace App\Http\Middleware;

use App\Services\Connectivity\ApiConversationRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Record metadata for inbound /api requests without touching bodies, headers,
 * tokens or query strings. Monitoring must never break the request.
 */
class RecordApiConversation
{
    public function __construct(private readonly ApiConversationRecorder $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->record($request, 500, $started);

            throw $exception;
        }

        $this->record($request, $response->getStatusCode(), $started);

        return $response;
    }

    private function record(Request $request, int $status, int $started): void
    {
        try {
            $latency = (int) round((hrtime(true) - $started) / 1_000_000);
            $this->recorder->inbound($request, $status, $latency);
        } catch (Throwable) {
            // Never interfere with the API request because monitoring failed.
        }
    }
}
