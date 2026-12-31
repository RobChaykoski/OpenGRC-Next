<?php

namespace App\Http\Controllers\API;

use App\Exceptions\EndpointCredentialException;
use App\Http\Controllers\Controller;
use App\Models\EndpointDevice;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use App\Services\Endpoint\EndpointCredentialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class EndpointDeviceController extends Controller
{
    public function __construct(
        private readonly EndpointAuthorization $authorization,
        private readonly EndpointCredentialService $credentials,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $decision = $this->authorization->evaluate($user, 'endpoint.device.read');
        if (! $decision['allowed']) {
            return $this->forbidden($user, 'endpoint.device.read', $decision['reason']);
        }

        $query = EndpointDevice::query()->orderByDesc('id');
        if ($request->filled('client_id')) {
            $query->where('client_id', trim((string) $request->query('client_id')));
        }
        $scope = $this->authorization->scopedClients($user);
        if ($scope !== null) {
            if ($scope === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('client_id', $scope);
            }
        }

        return response()->json([
            'data' => $query->limit(100)->get()->map(fn (EndpointDevice $device): array => $this->payload($device))->all(),
        ], 200, $this->noStore());
    }

    public function storeEnrollmentToken(Request $request): JsonResponse
    {
        $user = $this->user($request);
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $validated = $request->validate([
            'client_id' => ['required', 'string', 'max:64'],
            'asset_identifier' => ['required', 'string', 'max:255'],
            'expires_minutes' => ['nullable', 'integer', 'min:1', 'max:15'],
        ]);

        $decision = $this->authorization->evaluate($user, 'endpoint.device.enroll', [
            'client_id' => trim((string) $validated['client_id']),
        ]);
        if (! $decision['allowed']) {
            return $this->forbidden($user, 'endpoint.device.enroll', $decision['reason']);
        }

        try {
            $issued = $this->credentials->issueEnrollmentToken(
                $user,
                (string) $validated['client_id'],
                (string) $validated['asset_identifier'],
                isset($validated['expires_minutes']) ? (int) $validated['expires_minutes'] : null,
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $token = $issued['token'];

        return response()->json([
            'data' => [
                'id' => (int) $token->getKey(),
                'client_id' => (string) $token->client_id,
                'asset_identifier' => (string) $token->asset_identifier,
                'token' => $issued['plain'],
                'expires_at' => Carbon::parse($token->expires_at)->toIso8601ZuluString(),
            ],
        ], 201, $this->noStore());
    }

    public function revoke(Request $request, EndpointDevice $device): JsonResponse
    {
        $user = $this->user($request);
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $decision = $this->authorization->evaluate($user, 'endpoint.device.revoke', [
            'client_id' => (string) $device->client_id,
            'asset_identifier' => (string) $device->asset_identifier,
        ]);
        if (! $decision['allowed']) {
            return $this->forbidden($user, 'endpoint.device.revoke', $decision['reason']);
        }

        try {
            $revoked = $this->credentials->revokeDevice($device, (string) $validated['reason']);
        } catch (EndpointCredentialException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        return response()->json(['message' => 'Endpoint device revoked.', 'data' => $this->payload($revoked)], 200, $this->noStore());
    }

    private function user(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    private function forbidden(User $user, string $ability, ?string $reason): JsonResponse
    {
        $this->authorization->logDenial($user, $ability, $reason ?? 'denied');

        return response()->json([
            'message' => $this->authorization->denialMessage($ability, $reason),
            'ability' => $ability,
        ], 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(EndpointDevice $device): array
    {
        return [
            'id' => (int) $device->getKey(),
            'client_id' => (string) $device->client_id,
            'asset_identifier' => (string) $device->asset_identifier,
            'hostname' => $device->hostname,
            'os' => $device->os,
            'os_version' => $device->os_version,
            'arch' => $device->arch,
            'alg' => (string) $device->alg,
            'status' => (string) $device->status,
            'enrolled_at' => $device->enrolled_at?->toIso8601ZuluString(),
            'last_seen_at' => $device->last_seen_at?->toIso8601ZuluString(),
            'revoked_at' => $device->revoked_at?->toIso8601ZuluString(),
            'revoke_reason' => $device->revoke_reason,
        ];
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
