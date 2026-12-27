<?php

namespace App\Services\Evidence;

use App\Enums\DocumentClassification;
use App\Enums\EvidenceArtifactQuarantineStatus;
use App\Enums\EvidenceArtifactScanStatus;
use App\Enums\EvidenceIntegrityStatus;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceRecord;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Store original evidence bytes on the private disk and record their artifact
 * row (ADR 0072).
 *
 * The storage path is derived from the record id and SHA-256, never from a
 * caller-supplied name; the caller's file name is metadata only.
 */
final class EvidenceArtifactStore
{
    public function store(
        EvidenceRecord $record,
        string $contents,
        string $mediaType,
        ?string $originalName = null,
        ?DocumentClassification $classification = null,
        ?int $retentionPolicyId = null,
    ): EvidenceArtifact {
        if (! $record->exists) {
            throw new InvalidArgumentException('An evidence artifact must belong to a stored evidence record.');
        }

        if ($contents === '') {
            throw new InvalidArgumentException('An evidence artifact cannot be empty.');
        }

        $mediaType = trim($mediaType);

        if ($mediaType === '' || mb_strlen($mediaType) > 127) {
            throw new InvalidArgumentException('A valid media type is required.');
        }

        $sha256 = hash('sha256', $contents);
        $disk = 'private';
        $path = 'evidence-artifacts/'.$record->getKey().'/'.$sha256;

        $existing = EvidenceArtifact::query()
            ->where('evidence_record_id', $record->getKey())
            ->where('sha256', $sha256)
            ->first();

        if ($existing instanceof EvidenceArtifact) {
            return $existing;
        }

        if (! Storage::disk($disk)->put($path, $contents)) {
            throw new RuntimeException('The evidence artifact could not be written to private storage.');
        }

        return EvidenceArtifact::create([
            'evidence_record_id' => $record->getKey(),
            'asset_id' => $record->asset_id,
            'disk' => $disk,
            'path' => $path,
            'original_name' => $this->safeName($originalName),
            'media_type' => $mediaType,
            'byte_size' => strlen($contents),
            'sha256' => $sha256,
            'malware_scan_status' => EvidenceArtifactScanStatus::Unknown,
            'quarantine_status' => EvidenceArtifactQuarantineStatus::Normal,
            'integrity_status' => EvidenceIntegrityStatus::Verified,
            'classification' => $classification ?? $record->classification ?? DocumentClassification::Internal,
            'retention_policy_id' => $retentionPolicyId ?? $record->retention_policy_id,
            'legal_hold_status' => false,
        ]);
    }

    private function safeName(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[\x00-\x1F\x7F]/u', '', $base) ?? '';

        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }

        return mb_substr($base, 0, 255);
    }
}
