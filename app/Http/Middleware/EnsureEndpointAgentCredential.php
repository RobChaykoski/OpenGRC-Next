<?php

namespace App\Http\Middleware;

use App\Services\Endpoint\EndpointCredentialService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticate a first-party endpoint agent with a device-bound, expiring and
 * revocable opaque bearer credential. Browser sessions are never accepted.
 */
class EnsureEndpointAgentCredential
{
    public function __construct(private readonly EndpointCredentialService $credentials) {}

    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $bearer = $request->bearerToken();
        if (! is_string($bearer) || $bearer === '') {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $context = $this->credentials->authenticate($bearer);
        if ($context === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $device = $context['device'];
        $credential = $context['credential'];
        if ($ability !== null && $ability !== '' && ! $credential->hasAbility($ability)) {
            return response()->json(['message' => 'The credential is missing the '.$ability.' scope.'], 403);
        }

        $request->attributes->set('endpoint_agent_device', $device);
        $request->attributes->set('endpoint_agent_credential', $credential);
        $request->attributes->set('endpoint_agent', [
            'device_id' => (int) $device->getKey(),
            'credential_id' => (int) $credential->getKey(),
            'client_id' => (string) $device->client_id,
            'asset_identifier' => (string) $device->asset_identifier,
            'abilities' => $credential->abilities ?? [],
        ]);

        return $next($request);
    }
}
