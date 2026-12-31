<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\EndpointUpdateJob;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Operator and approval API for structured endpoint update jobs.
 */
class EndpointUpdateJobController extends Controller
{
    public function __construct(private readonly EndpointAuthorization $authorization) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', EndpointUpdateJob::class);

        $query = EndpointUpdateJob::query()->orderByDesc('id');
        if ($request->filled('client_id')) {
            $query->where('client_id', (string) $request->query('client_id'));
        }
        if ($request->filled('asset_identifier')) {
            $query->where('asset_identifier', $this->normalizeAsset((string) $request->query('asset_identifier')));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        $user = $request->user();
        if ($user instanceof User) {
            $scope = $this->authorization->scopedClients($user);
            if ($scope !== null) {
                if ($scope === []) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('client_id', $scope);
                }
            }
        }

        return response()->json(['data' => $query->limit(100)->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', EndpointUpdateJob::class);

        $validated = $request->validate([
            'client_id' => ['required', 'string', 'max:64'],
            'asset_identifier' => ['required', 'string', 'max:255'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'kind' => ['required', 'string', 'in:windows_update,winget'],
            'identifiers' => ['required', 'array', 'min:1', 'max:100'],
            'identifiers.*' => ['required', 'string', 'max:191'],
            'reason' => ['required', 'string', 'max:1000'],
            'maintenance_after' => ['nullable', 'date'],
            'maintenance_before' => ['nullable', 'date', 'after:maintenance_after'],
        ]);

        $user = $request->user();
        if ($user instanceof User) {
            $decision = $this->authorization->evaluate($user, 'endpoint.update.request', [
                'client_id' => trim((string) $validated['client_id']),
            ]);
            if (! $decision['allowed']) {
                $this->authorization->logDenial($user, 'endpoint.update.request', $decision['reason'] ?? 'denied');

                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }

        $identifiers = array_values(array_unique($validated['identifiers']));
        $problem = $this->identifierProblem($validated['kind'], $identifiers);
        if ($problem !== null) {
            return response()->json(['message' => $problem, 'errors' => ['identifiers' => [$problem]]], 422);
        }

        $job = EndpointUpdateJob::create([
            'client_id' => trim($validated['client_id']),
            'asset_identifier' => $this->normalizeAsset($validated['asset_identifier']),
            'hostname' => $validated['hostname'] ?? null,
            'kind' => $validated['kind'],
            'identifiers' => $identifiers,
            'status' => EndpointUpdateJob::STATUS_PENDING_APPROVAL,
            'reason' => $validated['reason'],
            'maintenance_after' => $validated['maintenance_after'] ?? null,
            'maintenance_before' => $validated['maintenance_before'] ?? null,
            'requested_by' => $user?->getKey(),
            'requested_at' => now(),
        ]);

        return response()->json(['message' => 'Update job requested for approval.', 'data' => $job], 201);
    }

    public function approve(Request $request, EndpointUpdateJob $job): JsonResponse
    {
        $this->authorize('update', $job);
        $user = $request->user();

        if ($user instanceof User) {
            $decision = $this->authorization->evaluate($user, 'endpoint.update.approve', [
                'client_id' => (string) $job->client_id,
                'requested_by' => $job->requested_by,
            ]);
            if (! $decision['allowed']) {
                $this->authorization->logDenial($user, 'endpoint.update.approve', $decision['reason'] ?? 'denied');

                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }
        if ($job->status !== EndpointUpdateJob::STATUS_PENDING_APPROVAL) {
            return response()->json(['message' => 'Only a pending update job can be approved.'], 409);
        }

        $job->forceFill([
            'status' => EndpointUpdateJob::STATUS_APPROVED,
            'decided_by' => $user?->getKey(),
            'decided_at' => now(),
        ])->save();

        return response()->json(['message' => 'Update job approved.', 'data' => $job]);
    }

    public function reject(Request $request, EndpointUpdateJob $job): JsonResponse
    {
        $this->authorize('update', $job);
        $user = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        if ($user instanceof User) {
            $decision = $this->authorization->evaluate($user, 'endpoint.update.reject', [
                'client_id' => (string) $job->client_id,
                'requested_by' => $job->requested_by,
            ]);
            if (! $decision['allowed']) {
                $this->authorization->logDenial($user, 'endpoint.update.reject', $decision['reason'] ?? 'denied');

                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }
        if ($job->status !== EndpointUpdateJob::STATUS_PENDING_APPROVAL) {
            return response()->json(['message' => 'Only a pending update job can be rejected.'], 409);
        }

        $job->forceFill([
            'status' => EndpointUpdateJob::STATUS_REJECTED,
            'decided_by' => $user?->getKey(),
            'decided_at' => now(),
            'decision_note' => $validated['reason'],
        ])->save();

        return response()->json(['message' => 'Update job rejected.', 'data' => $job]);
    }

    private function normalizeAsset(string $asset): string
    {
        return strtolower(trim($asset));
    }

    /**
     * @param  array<int, string>  $identifiers
     */
    private function identifierProblem(string $kind, array $identifiers): ?string
    {
        foreach ($identifiers as $identifier) {
            $id = trim($identifier);
            if ($kind === 'windows_update' && preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $id) !== 1) {
                return 'Windows Update identifiers must be update GUIDs.';
            }
            if ($kind === 'winget' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$/', $id) !== 1) {
                return 'winget identifiers must be exact package ids.';
            }
        }

        return null;
    }
}
