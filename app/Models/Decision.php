<?php

namespace App\Models;

use App\Enums\DecisionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A durable human governance decision (ADR 0072).
 *
 * Accepting a risk or an exception is separate from the technical result; the
 * decision records who decided it, under what authority, why, and when it must
 * be reviewed.
 */
class Decision extends Model
{
    use LogsActivity;

    protected $fillable = [
        'decision_type',
        'subject_type',
        'subject_id',
        'actor_id',
        'authority',
        'decided_at',
        'rationale',
        'scope',
        'supporting_evidence_id',
        'expires_at',
        'review_at',
        'previous_decision_id',
    ];

    protected $casts = [
        'decision_type' => DecisionType::class,
        'decided_at' => 'datetime',
        'scope' => 'array',
        'expires_at' => 'datetime',
        'review_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Decisions are durable records; record a new decision with previous_decision_id instead.'));
        static::deleting(fn () => throw new LogicException('Decisions cannot be deleted.'));
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function supportingEvidence(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class, 'supporting_evidence_id');
    }

    public function previousDecision(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_decision_id');
    }

    public function nextDecisions(): HasMany
    {
        return $this->hasMany(self::class, 'previous_decision_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['decision_type', 'subject_type', 'subject_id', 'actor_id', 'decided_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
