<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\EndpointPolicyBundle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signed endpoint policy bundle delivery.
 *
 * The caller is an endpoint agent holding a scoped, client-bound token. The
 * server serves the latest published envelope; signature verification happens
 * on the agent with the pinned Ed25519 public key. No signing key exists here.
 */
class EndpointAgentController extends Controller
{
    public function policy(Request $request): JsonResponse|Response
    {
        $bundle = EndpointPolicyBundle::query()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first();

        if (! $bundle instanceof EndpointPolicyBundle) {
            return response()->json(['message' => 'No endpoint policy has been published.'], 404);
        }

        $etag = '"'.$bundle->payload_sha256.'"';

        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'no-store',
                'X-OpenGRC-Policy-Version' => $bundle->version,
            ]);
        }

        return response()->json($bundle->envelope, 200, [
            'ETag' => $etag,
            'Cache-Control' => 'no-store',
            'X-OpenGRC-Policy-Version' => $bundle->version,
        ]);
    }
}
