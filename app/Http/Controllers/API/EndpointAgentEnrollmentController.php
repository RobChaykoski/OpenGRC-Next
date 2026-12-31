<?php

namespace App\Http\Controllers\API;

use App\Exceptions\EndpointCredentialException;
use App\Http\Controllers\Controller;
use App\Services\Endpoint\EndpointCredentialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class EndpointAgentEnrollmentController extends Controller
{
    public function enroll(Request $request, EndpointCredentialService $credentials): JsonResponse
    {
        $validated = $request->validate([
            'enrollment_token' => ['required', 'string', 'max:255'],
            'asset_identifier' => ['required', 'string', 'max:255'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'os' => ['nullable', 'string', 'max:64'],
            'os_version' => ['nullable', 'string', 'max:128'],
            'arch' => ['nullable', 'string', 'max:32'],
            'alg' => ['required', 'string', 'max:64'],
            'ed25519_public_key' => ['required', 'string', 'max:512'],
            'mldsa65_public_key' => ['required', 'string', 'max:4096'],
        ]);

        try {
            $enrolled = $credentials->enroll(
                $validated['enrollment_token'],
                $validated['asset_identifier'],
                [
                    'hostname' => $validated['hostname'] ?? null,
                    'os' => $validated['os'] ?? null,
                    'os_version' => $validated['os_version'] ?? null,
                    'arch' => $validated['arch'] ?? null,
                    'alg' => $validated['alg'],
                    'ed25519_public_key' => $validated['ed25519_public_key'],
                    'mldsa65_public_key' => $validated['mldsa65_public_key'],
                ],
            );
        } catch (EndpointCredentialException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status, $this->noStore());
        }

        $device = $enrolled['device'];
        $token = $enrolled['plain'];
        $expires = $enrolled['expires_at'];

        return response()->json([
            'data' => [
                'device_id' => (int) $device->getKey(),
                'client_id' => (string) $device->client_id,
                'asset_identifier' => (string) $device->asset_identifier,
                'alg' => (string) $device->alg,
                'token' => $token,
                'expires_at' => Carbon::parse($expires)->toIso8601ZuluString(),
                'renew_url' => url('/api/v1/agent/credentials/renew'),
            ],
        ], 201, $this->noStore());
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
