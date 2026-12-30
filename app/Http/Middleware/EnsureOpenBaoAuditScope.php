<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureOpenBaoAuditScope
{
    public const ABILITY = 'openbao.audit.write';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $user || ! $token) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! $token instanceof PersonalAccessToken) {
            return response()->json([
                'message' => 'This endpoint requires a scoped API token, not a browser session.',
            ], 403);
        }

        if (! $token->can(self::ABILITY)) {
            return response()->json([
                'message' => 'The token is missing the openbao.audit.write scope.',
            ], 403);
        }

        if (! is_string($token->client_id) || trim($token->client_id) === '') {
            return response()->json([
                'message' => 'The token is not bound to a client.',
            ], 403);
        }

        return $next($request);
    }
}
