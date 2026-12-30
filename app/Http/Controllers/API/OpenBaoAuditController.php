<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Secrets\OpenBaoAuditIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receive metadata-only KV data-path audit events from the OpenBao audit
 * shipper. No secret values, request bodies or raw tokens are accepted.
 */
class OpenBaoAuditController extends Controller
{
    public function store(Request $request, OpenBaoAuditIngestor $ingestor): JsonResponse
    {
        $validated = $request->validate([
            'sha256' => ['required', 'string', 'size:64'],
            'events' => ['required', 'array', 'min:1', 'max:500'],
            'events.*.audit_request_id' => ['required', 'string', 'max:191'],
            'events.*.occurred_at' => ['required', 'date'],
            'events.*.operation' => ['required', 'string', 'in:read,create,update,delete,patch'],
            'events.*.path' => ['required', 'string', 'max:255', 'starts_with:secret/data/'],
            'events.*.allowed' => ['required', 'boolean'],
            'events.*.token_display_name' => ['nullable', 'string', 'max:191'],
            'events.*.token_policies' => ['nullable', 'array', 'max:20'],
            'events.*.token_policies.*' => ['string', 'max:128'],
            'events.*.token_accessor_hash' => ['nullable', 'string', 'max:191'],
            'events.*.remote_address' => ['nullable', 'string', 'max:64'],
        ]);

        $canonical = $this->canonical($validated['events']);
        $digest = hash('sha256', $canonical);

        if (! hash_equals($validated['sha256'], $digest)) {
            return response()->json([
                'message' => 'The audit batch checksum does not match the payload.',
                'errors' => ['sha256' => ['The audit batch checksum does not match the payload.']],
            ], 422);
        }

        $result = $ingestor->ingest($validated['events']);

        return response()->json($result + ['status' => 'accepted', 'sha256' => $digest], 202);
    }

    /**
     * @param  array<int, array<string, mixed>>  $payload
     */
    private function canonical(array $payload): string
    {
        $sort = function (mixed &$value) use (&$sort): void {
            if (! is_array($value)) {
                return;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as &$child) {
                $sort($child);
            }
        };

        $sort($payload);

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
