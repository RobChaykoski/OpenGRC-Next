<?php

namespace App\Http\Controllers\API;

use App\Exceptions\EndpointCredentialException;
use App\Http\Controllers\Controller;
use App\Models\EndpointAgentCredential;
use App\Models\EndpointDevice;
use App\Services\Endpoint\EndpointCredentialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class EndpointCredentialController extends Controller
{
    public function challenge(Request $request, EndpointCredentialService $credentials): JsonResponse
    {
        $device = $request->attributes->get('endpoint_agent_device');
        $credential = $request->attributes->get('endpoint_agent_credential');
        if (! $device instanceof EndpointDevice || ! $credential instanceof EndpointAgentCredential) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $challenge = $credentials->issueChallenge($device, $credential);

        return response()->json([
            'data' => [
                'device_id' => (int) $device->getKey(),
                'nonce' => $challenge['nonce'],
                'expires_at' => Carbon::parse($challenge['expires_at'])->toIso8601ZuluString(),
            ],
        ], 200, $this->noStore());
    }

    public function renew(Request $request, EndpointCredentialService $credentials): JsonResponse
    {
        $device = $request->attributes->get('endpoint_agent_device');
        $credential = $request->attributes->get('endpoint_agent_credential');
        if (! $device instanceof EndpointDevice || ! $credential instanceof EndpointAgentCredential) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'nonce' => ['required', 'string', 'max:255'],
            'ed25519_signature' => ['required', 'string', 'max:512'],
            'mldsa65_signature' => ['required', 'string', 'max:8192'],
        ]);

        try {
            $renewed = $credentials->renew(
                $device,
                $credential,
                $validated['nonce'],
                $validated['ed25519_signature'],
                $validated['mldsa65_signature'],
            );
        } catch (EndpointCredentialException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status, $this->noStore());
        }

        return response()->json([
            'data' => [
                'device_id' => (int) $device->getKey(),
                'token' => $renewed['plain'],
                'expires_at' => Carbon::parse($renewed['expires_at'])->toIso8601ZuluString(),
                'alg' => (string) config('endpoint_agent.algorithm'),
            ],
        ], 200, $this->noStore());
    }

    /**
     * @return array<string, string>
     */
    private function noStore(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ];
    }
}
