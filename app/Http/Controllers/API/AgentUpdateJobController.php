<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\EndpointUpdateJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Agent-facing structured update job delivery and result reporting.
 *
 * Tokens are client-bound by EnsureEvidenceWriteScope. Each request also names
 * the asset identifier, and a job is only visible to the same client and asset.
 */
class AgentUpdateJobController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'asset_identifier' => ['required', 'string', 'max:255'],
        ]);
        $clientId = $this->clientId($request);
        $asset = strtolower(trim($validated['asset_identifier']));
        if ($clientId === '' || $asset !== $this->agentAsset($request)) {
            Log::warning('Endpoint update job access denied', [
                'device_id' => $this->agentContext($request)['device_id'] ?? null,
                'operation' => 'index',
            ]);

            return response()->json(['message' => 'Update job was not found for this agent.'], 404);
        }
        $now = Carbon::now();

        $jobs = EndpointUpdateJob::query()
            ->where('client_id', $clientId)
            ->where('asset_identifier', $asset)
            ->where('status', EndpointUpdateJob::STATUS_APPROVED)
            ->where(fn ($q) => $q->whereNull('maintenance_after')->orWhere('maintenance_after', '<=', $now))
            ->where(fn ($q) => $q->whereNull('maintenance_before')->orWhere('maintenance_before', '>=', $now))
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->map(fn (EndpointUpdateJob $job): array => $this->payload($job))
            ->all();

        return response()->json(['data' => $jobs]);
    }

    public function claim(Request $request, EndpointUpdateJob $job): JsonResponse
    {
        $validated = $request->validate([
            'asset_identifier' => ['required', 'string', 'max:255'],
        ]);
        if (! $this->matches($request, $job, $validated['asset_identifier'])) {
            return response()->json(['message' => 'Update job was not found for this agent.'], 404);
        }
        if ($job->status !== EndpointUpdateJob::STATUS_APPROVED) {
            return response()->json(['message' => 'Update job is not claimable.'], 409);
        }
        if (! $job->isWindowOpen()) {
            return response()->json(['message' => 'Outside the maintenance window.'], 409);
        }

        $updated = EndpointUpdateJob::query()
            ->whereKey($job->getKey())
            ->where('status', EndpointUpdateJob::STATUS_APPROVED)
            ->update([
                'status' => EndpointUpdateJob::STATUS_DISPATCHED,
                'claimed_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

        if ($updated !== 1) {
            return response()->json(['message' => 'Update job was already claimed.'], 409);
        }

        $job->refresh();

        return response()->json(['data' => $this->payload($job)]);
    }

    public function result(Request $request, EndpointUpdateJob $job): JsonResponse
    {
        $validated = $request->validate([
            'asset_identifier' => ['required', 'string', 'max:255'],
            'success' => ['required', 'boolean'],
            'installed' => ['nullable', 'array', 'max:100'],
            'installed.*' => ['string', 'max:191'],
            'failed' => ['nullable', 'array', 'max:100'],
            'failed.*' => ['string', 'max:191'],
            'reboot_required' => ['nullable', 'boolean'],
            'error' => ['nullable', 'string', 'max:1000'],
        ]);
        if (! $this->matches($request, $job, $validated['asset_identifier'])) {
            return response()->json(['message' => 'Update job was not found for this agent.'], 404);
        }
        if (in_array($job->status, [EndpointUpdateJob::STATUS_COMPLETED, EndpointUpdateJob::STATUS_FAILED], true)) {
            return response()->json(['message' => 'Update job result was already recorded.', 'data' => $this->payload($job)], 200);
        }
        if ($job->status !== EndpointUpdateJob::STATUS_DISPATCHED) {
            return response()->json(['message' => 'Update job has not been claimed.'], 409);
        }

        $result = [
            'success' => (bool) $validated['success'],
            'installed' => array_values($validated['installed'] ?? []),
            'failed' => array_values($validated['failed'] ?? []),
            'reboot_required' => (bool) ($validated['reboot_required'] ?? false),
            'error' => $validated['error'] ?? null,
        ];

        $job->forceFill([
            'status' => $result['success'] ? EndpointUpdateJob::STATUS_COMPLETED : EndpointUpdateJob::STATUS_FAILED,
            'finished_at' => Carbon::now(),
            'result' => $result,
        ])->save();

        return response()->json(['message' => 'Update job result recorded.', 'data' => $this->payload($job)]);
    }

    private function clientId(Request $request): string
    {
        return trim((string) ($this->agentContext($request)['client_id'] ?? ''));
    }

    private function agentAsset(Request $request): string
    {
        return strtolower(trim((string) ($this->agentContext($request)['asset_identifier'] ?? '')));
    }

    /**
     * @return array<string, mixed>
     */
    private function agentContext(Request $request): array
    {
        $context = $request->attributes->get('endpoint_agent');

        return is_array($context) ? $context : [];
    }

    private function matches(Request $request, EndpointUpdateJob $job, string $assetIdentifier): bool
    {
        $asset = strtolower(trim($assetIdentifier));

        return $this->clientId($request) !== ''
            && $this->clientId($request) === $job->client_id
            && $asset === $this->agentAsset($request)
            && $job->asset_identifier === $asset;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(EndpointUpdateJob $job): array
    {
        return [
            'id' => $job->getKey(),
            'kind' => $job->kind,
            'identifiers' => $job->identifiers,
            'status' => $job->status,
            'maintenance_after' => $job->maintenance_after?->toIso8601ZuluString(),
            'maintenance_before' => $job->maintenance_before?->toIso8601ZuluString(),
            'claimable' => $job->status === EndpointUpdateJob::STATUS_APPROVED && $job->isWindowOpen(),
            'result' => $job->result,
            'finished_at' => $job->finished_at?->toIso8601ZuluString(),
        ];
    }
}
