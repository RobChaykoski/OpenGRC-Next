<?php

namespace App\Models;

use App\Enums\DocumentClassification;
use App\Enums\EvidenceArtifactQuarantineStatus;
use App\Enums\EvidenceArtifactScanStatus;
use App\Enums\EvidenceIntegrityStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * The original bytes or metadata for an evidence record (ADR 0072).
 *
 * Artifact identity (path, hash, size, media type) is immutable. Operational
 * metadata (scan result, quarantine, integrity verification, retention and
 * legal hold) may change so a suspected artifact can be quarantined without
 * rewriting the evidence record.
 */
class EvidenceArtifact extends Model
{
    private const IMMUTABLE_FIELDS = [
        'evidence_record_id',
        'asset_id',
        'disk',
        'path',
        'original_name',
        'media_type',
        'byte_size',
        'sha256',
        'canonical_sha256',
        'compression',
    ];

    protected $fillable = [
        'evidence_record_id',
        'asset_id',
        'disk',
        'path',
        'original_name',
        'media_type',
        'byte_size',
        'sha256',
        'canonical_sha256',
        'compression',
        'malware_scan_status',
        'quarantine_status',
        'integrity_status',
        'classification',
        'retention_policy_id',
        'legal_hold_status',
        'disposed_at',
        'disposal_method',
    ];

    protected $hidden = [
        'path',
    ];

    protected $casts = [
        'byte_size' => 'integer',
        'malware_scan_status' => EvidenceArtifactScanStatus::class,
        'quarantine_status' => EvidenceArtifactQuarantineStatus::class,
        'integrity_status' => EvidenceIntegrityStatus::class,
        'classification' => DocumentClassification::class,
        'legal_hold_status' => 'boolean',
        'disposed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $artifact): void {
            foreach (self::IMMUTABLE_FIELDS as $field) {
                if ($artifact->isDirty($field)) {
                    throw new LogicException('Evidence artifact identity is immutable.');
                }
            }
        });

        static::deleting(fn () => throw new LogicException('Evidence artifacts are append-only.'));
    }

    public function evidenceRecord(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class, 'evidence_record_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function retentionPolicy(): BelongsTo
    {
        return $this->belongsTo(EvidenceRetentionPolicy::class, 'retention_policy_id');
    }

    /**
     * @return HasMany<LegalHold, $this>
     */
    public function legalHolds(): HasMany
    {
        return $this->hasMany(LegalHold::class, 'evidence_artifact_id');
    }

    public function isDisposed(): bool
    {
        return $this->disposed_at !== null;
    }

    /**
     * Recompute the stored artifact hash and record whether it still matches.
     * An artifact with no stored bytes (manifest metadata only) cannot be
     * verified and stays unverified.
     */
    public function verifyIntegrity(): bool
    {
        if (! is_string($this->path) || $this->path === '') {
            return false;
        }

        $disk = Storage::disk($this->disk ?: 'private');

        if (! $disk->exists($this->path)) {
            $this->markIntegrity(EvidenceIntegrityStatus::Failed);

            return false;
        }

        $contents = $disk->get($this->path);

        if (! is_string($contents)) {
            $this->markIntegrity(EvidenceIntegrityStatus::Failed);

            return false;
        }

        $matches = hash_equals((string) $this->sha256, hash('sha256', $contents));
        $this->markIntegrity($matches ? EvidenceIntegrityStatus::Verified : EvidenceIntegrityStatus::Failed);

        return $matches;
    }

    public function markQuarantined(): void
    {
        $this->forceFill(['quarantine_status' => EvidenceArtifactQuarantineStatus::Quarantined])->save();
    }

    public function releaseQuarantine(): void
    {
        $this->forceFill(['quarantine_status' => EvidenceArtifactQuarantineStatus::Released])->save();
    }

    private function markIntegrity(EvidenceIntegrityStatus $status): void
    {
        if ($this->integrity_status === $status) {
            return;
        }

        $this->forceFill(['integrity_status' => $status])->save();
    }
}
