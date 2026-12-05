<?php

namespace App\Services\Network;

use App\Models\EvidenceRecord;
use App\Models\NetworkConfigBaseline;
use InvalidArgumentException;

/**
 * Approve and compare the configuration hash for a device.
 *
 * A baseline is a human approval of a captured hash, not an inference that the
 * configuration is good. A device with no baseline is Unknown; a changed hash is
 * drift, even when the new configuration is also hardened.
 */
final class NetworkConfigBaselineService
{
    public function forExternalId(string $externalId): ?NetworkConfigBaseline
    {
        return NetworkConfigBaseline::query()
            ->where('external_id', $this->externalId($externalId))
            ->first();
    }

    public function latestRecord(string $device): ?EvidenceRecord
    {
        $externalId = $this->externalId($device);

        $record = EvidenceRecord::query()
            ->where('external_id', $externalId)
            ->where('evidence_type', NetworkPostureIngestor::EVIDENCE_TYPE)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();

        if ($record instanceof EvidenceRecord) {
            return $record;
        }

        $hostname = strtolower(str_starts_with(trim($device), 'network:')
            ? substr(trim($device), 8)
            : trim($device));

        return EvidenceRecord::query()
            ->where('evidence_type', NetworkPostureIngestor::EVIDENCE_TYPE)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get()
            ->first(fn (EvidenceRecord $candidate): bool => strtolower((string) data_get($candidate->payload, 'identity.hostname')) === $hostname);
    }

    public function approve(string $device, ?int $approvedBy = null, ?string $note = null): NetworkConfigBaseline
    {
        $record = $this->latestRecord($device);

        if ($record === null) {
            throw new InvalidArgumentException("No network-posture capture for [{$device}].");
        }

        $hash = $this->normaliseHash((string) data_get($record->payload, 'config.hash', ''));

        if ($hash === '') {
            throw new InvalidArgumentException('The latest capture has no configuration hash to approve.');
        }

        $externalId = (string) $record->external_id;

        return NetworkConfigBaseline::query()->updateOrCreate(
            ['external_id' => $externalId],
            [
                'asset_id' => $record->asset_id,
                'config_hash' => $hash,
                'approved_by' => $approvedBy,
                'approved_at' => now(),
                'note' => $note,
            ],
        );
    }

    public function drift(?string $hash, ?NetworkConfigBaseline $baseline): ?bool
    {
        if ($baseline === null || $hash === null || trim($hash) === '') {
            return null;
        }

        return ! hash_equals($baseline->config_hash, $this->normaliseHash($hash));
    }

    public function normaliseHash(string $hash): string
    {
        $hash = strtolower(trim($hash));

        return str_starts_with($hash, 'sha256:') ? substr($hash, 7) : $hash;
    }

    public function externalId(string $device): string
    {
        $device = trim($device);

        return str_starts_with($device, 'network:') ? $device : 'network:'.$device;
    }
}
