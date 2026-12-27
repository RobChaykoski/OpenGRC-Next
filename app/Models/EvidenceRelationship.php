<?php

namespace App\Models;

use App\Enums\EvidenceRelationshipType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use InvalidArgumentException;

/**
 * A typed, time-bounded link between evidence and another entity (ADR 0072).
 *
 * Inferred links are stored with a confidence rather than presented as
 * confirmed facts.
 */
class EvidenceRelationship extends Model
{
    protected $fillable = [
        'from_type',
        'from_id',
        'to_type',
        'to_id',
        'type',
        'valid_from',
        'valid_to',
        'confidence',
        'rationale',
        'created_by_type',
        'created_by_id',
    ];

    protected $casts = [
        'type' => EvidenceRelationshipType::class,
        'valid_from' => 'datetime',
        'valid_to' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $relationship): void {
            if ($relationship->from_type === $relationship->to_type
                && (int) $relationship->from_id === (int) $relationship->to_id) {
                throw new InvalidArgumentException('An evidence relationship cannot point at itself.');
            }

            if ($relationship->valid_from !== null
                && $relationship->valid_to !== null
                && $relationship->valid_to->lt($relationship->valid_from)) {
                throw new InvalidArgumentException('A relationship cannot end before it starts.');
            }
        });
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function from(): MorphTo
    {
        return $this->morphTo('from');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function to(): MorphTo
    {
        return $this->morphTo('to');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function createdBy(): MorphTo
    {
        return $this->morphTo('created_by');
    }

    /**
     * @param  Builder<EvidenceRelationship>  $query
     * @return Builder<EvidenceRelationship>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()));
    }
}
