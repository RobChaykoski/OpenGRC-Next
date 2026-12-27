<?php

namespace App\Models;

use App\Enums\ControlStatus;
use App\Enums\DocumentClassification;
use App\Enums\EvidenceIntegrityStatus;
use App\Enums\EvidenceProvenanceStatus;
use App\Enums\EvidenceQualityStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/**
 * A normalised, immutable measurement (ADR 0009).
 *
 * Corrections are new records with a later collected_at that point at the row
 * they replace. UPDATE and DELETE are blocked in the model and, where the
 * database supports it, by a trigger.
 */
class EvidenceRecord extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'source_id',
        'job_id',
        'external_id',
        'client_id',
        'asset_id',
        'control_id',
        'evidence_type',
        'status',
        'observed_at',
        'collected_at',
        'payload',
        'payload_sha256',
        'provenance_status',
        'quality_status',
        'integrity_status',
        'classification',
        'retention_policy_id',
        'idempotency_key',
        'supersedes_id',
        'ingested_at',
        'created_at',
    ];

    protected $casts = [
        'status' => ControlStatus::class,
        'payload' => 'array',
        'observed_at' => 'datetime',
        'collected_at' => 'datetime',
        'ingested_at' => 'datetime',
        'created_at' => 'datetime',
        'provenance_status' => EvidenceProvenanceStatus::class,
        'quality_status' => EvidenceQualityStatus::class,
        'integrity_status' => EvidenceIntegrityStatus::class,
        'classification' => DocumentClassification::class,
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Evidence records are append-only.'));
        static::deleting(fn () => throw new LogicException('Evidence records are append-only.'));
    }

    /**
     * @return BelongsTo<EvidenceSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(EvidenceSource::class, 'source_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(EvidenceJob::class, 'job_id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    /**
     * @return BelongsTo<Control, $this>
     */
    public function control(): BelongsTo
    {
        return $this->belongsTo(Control::class, 'control_id');
    }

    /**
     * The record this one replaces, if it is a correction.
     */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    public function supersededBy(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_id');
    }

    public function validations(): HasMany
    {
        return $this->hasMany(ControlValidation::class, 'evidence_record_id');
    }

    /**
     * @return HasMany<EvidenceArtifact, $this>
     */
    public function artifacts(): HasMany
    {
        return $this->hasMany(EvidenceArtifact::class, 'evidence_record_id');
    }

    public function retentionPolicy(): BelongsTo
    {
        return $this->belongsTo(EvidenceRetentionPolicy::class, 'retention_policy_id');
    }

    public function resultLinks(): HasMany
    {
        return $this->hasMany(ControlResultEvidence::class, 'evidence_record_id');
    }

    /**
     * @return HasMany<LegalHold, $this>
     */
    public function legalHolds(): HasMany
    {
        return $this->hasMany(LegalHold::class, 'evidence_record_id');
    }

    public function relationshipsFrom(): MorphMany
    {
        return $this->morphMany(EvidenceRelationship::class, 'from');
    }

    public function relationshipsTo(): MorphMany
    {
        return $this->morphMany(EvidenceRelationship::class, 'to');
    }

    public function hasActiveLegalHold(): bool
    {
        if ($this->legalHolds()->active()->exists()) {
            return true;
        }

        $artifactIds = $this->artifacts()->pluck('id');

        if ($artifactIds->isEmpty()) {
            return false;
        }

        if ($this->artifacts()->where('legal_hold_status', true)->exists()) {
            return true;
        }

        return LegalHold::query()
            ->active()
            ->whereIn('evidence_artifact_id', $artifactIds)
            ->exists();
    }
}
