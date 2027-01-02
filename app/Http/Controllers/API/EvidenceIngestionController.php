<?php

namespace App\Http\Controllers\API;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Http\Controllers\Controller;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Accept an external, hash-verified evidence snapshot.
 *
 * Producers send discovery, detection-coverage or other approved evidence
 * types. The payload is verified against the supplied SHA-256 before it reaches
 * the append-only evidence ledger. Tokens are scoped (evidence.write) and bound
 * to a client, so an external_id is unique per client and a replay returns the
 * original record instead of writing a second one.
 *
 * The record status is always Unknown: an external producer may describe what
 * it observed, but only a validation rule decides whether a control passed.
 *
 * `id` identifies the measured unit (for example a service or host). A replay
 * of the same evidence hash returns the original record. A changed snapshot
 * for the same id with a later capturedAt is stored as a new record linked by
 * supersedes_id so validation evaluates the latest measurement per unit.
 */
class EvidenceIngestionController extends Controller
{
    /**
     * Evidence types an external producer may submit. Keep this list explicit:
     * a free-text type would let a producer invent a control vocabulary.
     */
    public const EVIDENCE_TYPES = [
        'data-discovery',
        'detection-coverage',
        'adversary-emulation',
        'security-testing',
        'patch-verification',
        'backup-retention',
        'backup-verification',
        'identity-posture',
        'asset-inventory',
        'monitoring-posture',
        'container-posture',
        'reporting-assurance',
        'certificate-posture',
        'credential-rotation',
        'endpoint-dlp',
        'software-inventory',
        'endpoint-compliance',
        'endpoint-patch-status',
        'awareness-training',
        'detection-event',
        'ransomware-posture',
        'endpoint-detection-posture',
        'behaviour-detection-validation',
    ];

    public const AGENT_EVIDENCE_TYPES = [
        'software-inventory',
        'endpoint-compliance',
        'endpoint-patch-status',
    ];

    public function store(Request $request, EvidenceIngestor $ingestor): JsonResponse
    {
        $agent = $request->attributes->get('endpoint_agent');
        $isAgent = is_array($agent);
        $clientId = $isAgent
            ? trim((string) ($agent['client_id'] ?? ''))
            : (string) $request->user()?->currentAccessToken()?->client_id;

        if ($clientId === '') {
            return response()->json(['message' => 'The token is not bound to a client.'], 403);
        }

        $validated = $request->validate([
            'id' => ['required', 'string', 'max:191'],
            'sha256' => ['required', 'string', 'size:64'],
            'evidence' => ['required', 'array'],
            'evidenceType' => ['nullable', 'string', Rule::in(self::EVIDENCE_TYPES)],
            'capturedAt' => ['nullable', 'date'],
            'assetIdentifier' => ['nullable', 'string', 'max:255'],
            'controlIdentifier' => ['nullable', 'string', 'max:255'],
        ]);

        $evidenceType = $validated['evidenceType'] ?? 'data-discovery';

        if ($isAgent) {
            $agentAsset = strtolower(trim((string) ($agent['asset_identifier'] ?? '')));
            $providedAsset = strtolower(trim((string) ($validated['assetIdentifier'] ?? '')));
            if ($agentAsset === '' || ($providedAsset !== '' && $providedAsset !== $agentAsset)) {
                return response()->json(['message' => 'The evidence asset is outside the device binding.'], 403);
            }
            if (! in_array($evidenceType, self::AGENT_EVIDENCE_TYPES, true)) {
                return response()->json(['message' => 'This evidence type is not allowed for endpoint agents.'], 403);
            }
            $validated['assetIdentifier'] = $agentAsset;
        }

        $canonical = $this->canonical($validated['evidence']);
        $digest = hash('sha256', $canonical);

        if (! hash_equals($validated['sha256'], $digest)) {
            throw ValidationException::withMessages([
                'sha256' => 'The payload hash does not match the evidence.',
            ]);
        }

        // A replay of the same snapshot is always idempotent. A changed
        // payload under the same id is a new snapshot for the same unit (a
        // service or host), and must carry a capturedAt newer than the one it
        // supersedes. Omitting capturedAt keeps the original one-shot id
        // behaviour for callers that do not version their snapshots.
        $existing = EvidenceRecord::query()
            ->where('client_id', $clientId)
            ->where('external_id', $validated['id'])
            ->where('payload_sha256', $digest)
            ->first();

        if ($existing instanceof EvidenceRecord) {
            return $this->accepted($existing, 200);
        }

        $latest = EvidenceRecord::query()
            ->where('client_id', $clientId)
            ->where('external_id', $validated['id'])
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();

        $hasCapturedAt = isset($validated['capturedAt']);

        if (! $hasCapturedAt && $latest instanceof EvidenceRecord) {
            return $this->accepted($latest, 200);
        }

        $collectedAt = $hasCapturedAt
            ? CarbonImmutable::parse($validated['capturedAt'])->utc()
            : CarbonImmutable::now();

        if ($latest instanceof EvidenceRecord
            && $latest->collected_at !== null
            && $latest->collected_at->equalTo($collectedAt)) {
            throw ValidationException::withMessages([
                'capturedAt' => 'A different evidence snapshot for this id already exists at that capturedAt.',
            ]);
        }

        $source = EvidenceSource::firstOrCreate(
            ['name' => $this->sourceName($clientId, $evidenceType)],
            // A push source has no schedule: it must not look like a pull
            // source that never ran. The records still link to it.
            ['type' => EvidenceSourceType::Other, 'enabled' => false],
        );

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Completed,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        try {
            $record = $ingestor->ingest($source, $job, new NormalisedEvidence(
                externalId: $validated['id'],
                evidenceType: $evidenceType,
                status: ControlStatus::Unknown,
                collectedAt: $collectedAt,
                payload: $validated['evidence'],
                clientId: $clientId,
                assetIdentifier: $validated['assetIdentifier'] ?? null,
                controlIdentifier: $validated['controlIdentifier'] ?? null,
                supersedesId: $latest?->getKey(),
            ));
        } catch (QueryException $exception) {
            // Two dispatcher retries can race. The unique index is the
            // authority; return the row the winner wrote for this snapshot.
            $record = EvidenceRecord::query()
                ->where('client_id', $clientId)
                ->where('external_id', $validated['id'])
                ->where('payload_sha256', $digest)
                ->first();

            if (! $record instanceof EvidenceRecord) {
                throw $exception;
            }

            return $this->accepted($record, 200);
        }

        return $this->accepted($record, 201);
    }

    private function sourceName(string $clientId, string $evidenceType): string
    {
        return match ($evidenceType) {
            'data-discovery' => "Discovery: {$clientId}",
            'detection-coverage' => "Detection: {$clientId}",
            'adversary-emulation' => "Range: {$clientId}",
            'security-testing' => "AppSec: {$clientId}",
            'patch-verification' => "Patch verification: {$clientId}",
            'backup-retention' => "Backup retention: {$clientId}",
            'backup-verification' => "Backup verification: {$clientId}",
            'identity-posture' => "Identity posture: {$clientId}",
            'asset-inventory' => "Asset inventory: {$clientId}",
            'monitoring-posture' => "Monitoring posture: {$clientId}",
            'container-posture' => "Container posture: {$clientId}",
            'reporting-assurance' => "Reporting assurance: {$clientId}",
            'certificate-posture' => "Certificate posture: {$clientId}",
            'credential-rotation' => "Credential rotation: {$clientId}",
            'endpoint-dlp' => "Endpoint DLP: {$clientId}",
            'software-inventory' => "Endpoint software inventory: {$clientId}",
            'endpoint-compliance' => "Endpoint compliance: {$clientId}",
            'endpoint-patch-status' => "Endpoint patch status: {$clientId}",
            'ransomware-posture' => "Ransomware posture: {$clientId}",
            'endpoint-detection-posture' => "Endpoint detection posture: {$clientId}",
            'behaviour-detection-validation' => "Behaviour detection validation: {$clientId}",
            default => "External: {$clientId}",
        };
    }

    private function accepted(EvidenceRecord $record, int $status): JsonResponse
    {
        return response()->json([
            'evidenceId' => $record->getKey(),
            'status' => 'accepted',
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonical(array $payload): string
    {
        $this->sortKeys($payload);

        return json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sortKeys(array &$payload): void
    {
        ksort($payload);

        foreach ($payload as &$value) {
            if (is_array($value)) {
                $this->sortKeys($value);
            }
        }
    }
}
