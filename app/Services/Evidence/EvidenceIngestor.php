<?php

namespace App\Services\Evidence;

use App\Models\Asset;
use App\Models\Control;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Support\Evidence\NormalisedEvidence;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Store a normalised measurement exactly once.
 *
 * The payload is canonicalised before hashing so the same measurement always
 * produces the same digest, whatever order the source emitted its keys in.
 */
class EvidenceIngestor
{
    public function __construct(
        protected EvidenceHasher $hasher,
    ) {}

    public function ingest(
        EvidenceSource $source,
        EvidenceJob $job,
        NormalisedEvidence $evidence,
    ): EvidenceRecord {
        if ((int) $job->source_id !== (int) $source->getKey()) {
            throw new InvalidArgumentException('The job does not belong to the given evidence source.');
        }

        $payload = $this->hasher->canonicalize($evidence->payload);

        $collectedAt = $evidence->collectedAt->utc();

        // Connector measurements can repeat for the same asset over time, so the
        // measurement time is part of identity. API snapshots are additionally
        // deduplicated by (client_id, external_id), which is unique.
        $key = hash('sha256', implode('|', [
            (string) $source->getKey(),
            (string) ($evidence->clientId ?? ''),
            $evidence->externalId,
            $collectedAt->toIso8601ZuluString(),
        ]));

        $attributes = [
            'source_id' => $source->getKey(),
            'job_id' => $job->getKey(),
            'external_id' => $evidence->externalId,
            'client_id' => $evidence->clientId,
            'asset_id' => $this->matchAssetId($evidence->assetIdentifier, $payload),
            'control_id' => $this->resolveControlId($evidence->controlIdentifier),
            'evidence_type' => $evidence->evidenceType,
            'status' => $evidence->status,
            'observed_at' => $evidence->observedAt?->utc(),
            'collected_at' => $collectedAt,
            'payload' => $payload,
            'payload_sha256' => $this->hasher->hash($payload),
            'provenance_status' => $evidence->provenanceStatus,
            'quality_status' => $evidence->qualityStatus,
            'integrity_status' => $evidence->integrityStatus,
            'classification' => $evidence->classification,
            'retention_policy_id' => $evidence->retentionPolicyId,
            'supersedes_id' => $evidence->supersedesId,
            'ingested_at' => now(),
            'created_at' => now(),
        ];

        try {
            return EvidenceRecord::firstOrCreate(
                ['idempotency_key' => $key],
                $attributes,
            );
        } catch (QueryException $exception) {
            // Two workers can race to insert the same measurement. The unique
            // index is the authority; return the row the winner wrote.
            $existing = EvidenceRecord::query()
                ->where('idempotency_key', $key)
                ->first();

            if ($existing instanceof EvidenceRecord) {
                return $existing;
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function canonicalize(array $payload): array
    {
        return $this->hasher->canonicalize($payload);
    }

    /**
     * Match the evidence to one canonical asset.
     *
     * Connectors name hosts differently: Wazuh uses the agent name, PatchMon
     * the hostname, and some payloads carry the IP or a friendly name. Resolve
     * against every identifier a source supplies so the same host is one CMDB
     * record rather than an unlinked finding.
     *
     * @param  array<string, mixed>  $payload
     */
    public function matchAssetId(?string $identifier, array $payload = []): ?int
    {
        $identifiers = array_values(array_unique(array_filter([
            $identifier,
            data_get($payload, 'agent.name'),
            data_get($payload, 'agent.id'),
            data_get($payload, 'host.friendlyName'),
            data_get($payload, 'host.hostname'),
            data_get($payload, 'host.name'),
            data_get($payload, 'host.hostName'),
            data_get($payload, 'asset.identifier'),
            data_get($payload, 'device.name'),
        ], fn (mixed $value): bool => is_string($value) && trim($value) !== '')));

        foreach ($identifiers as $candidate) {
            $asset = Asset::query()
                ->where('name', $candidate)
                ->orWhere('hostname', $candidate)
                ->orWhere('asset_tag', $candidate)
                ->orWhere('endpoint_agent_id', $candidate)
                ->first();

            if ($asset !== null) {
                return $asset->getKey();
            }
        }

        $ips = array_values(array_unique(array_filter([
            data_get($payload, 'agent.ip'),
            data_get($payload, 'host.ip'),
            data_get($payload, 'host.ipAddress'),
            data_get($payload, 'host.ip_address'),
            data_get($payload, 'ip'),
        ], fn (mixed $value): bool => is_string($value) && trim($value) !== '')));

        if ($ips !== []) {
            $asset = Asset::query()->whereIn('ip_address', $ips)->first();

            if ($asset !== null) {
                return $asset->getKey();
            }
        }

        return null;
    }

    protected function resolveControlId(?string $identifier): ?int
    {
        if ($identifier === null || trim($identifier) === '') {
            return null;
        }

        $control = Control::query()
            ->where('code', $identifier)
            ->first();

        return $control?->getKey();
    }
}
