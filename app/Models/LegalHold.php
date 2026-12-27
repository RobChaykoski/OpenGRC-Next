<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A legal hold suspends retention disposal for an evidence record or artifact.
 *
 * Multiple holds can exist; a hold is active until released or expired, and
 * takes precedence over retention policies.
 */
class LegalHold extends Model
{
    use LogsActivity;

    protected $fillable = [
        'evidence_record_id',
        'evidence_artifact_id',
        'reason',
        'authority',
        'approved_by_id',
        'starts_at',
        'expires_at',
        'released_at',
        'released_by_id',
        'release_reason',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $hold): void {
            if ($hold->evidence_record_id === null && $hold->evidence_artifact_id === null) {
                throw new InvalidArgumentException('A legal hold must target an evidence record or an artifact.');
            }

            if ($hold->starts_at === null) {
                $hold->starts_at = now();
            }
        });

        static::deleting(fn () => throw new LogicException('Legal holds are released, not deleted.'));
    }

    public function evidenceRecord(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class);
    }

    public function evidenceArtifact(): BelongsTo
    {
        return $this->belongsTo(EvidenceArtifact::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by_id');
    }

    public function isActive(): bool
    {
        if ($this->released_at !== null) {
            return false;
        }

        if ($this->starts_at !== null && $this->starts_at->isFuture()) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    public function release(?int $userId = null, ?string $reason = null): void
    {
        if ($this->released_at !== null) {
            return;
        }

        $this->forceFill([
            'released_at' => now(),
            'released_by_id' => $userId,
            'release_reason' => $reason,
        ])->save();
    }

    /**
     * @param  Builder<LegalHold>  $query
     * @return Builder<LegalHold>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('released_at')
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['evidence_record_id', 'evidence_artifact_id', 'reason', 'released_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
