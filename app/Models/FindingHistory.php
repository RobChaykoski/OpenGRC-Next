<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An immutable snapshot of a finding state (ADR 0072).
 *
 * Findings keep their original conclusion and every later state transition
 * instead of overwriting history.
 */
class FindingHistory extends Model
{
    protected $fillable = [
        'finding_id',
        'status',
        'severity',
        'owner_id',
        'due_at',
        'reason',
        'changed_by_id',
        'metadata',
        'recorded_at',
    ];

    protected $casts = [
        'due_at' => 'datetime',
        'metadata' => 'array',
        'recorded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Finding history is immutable.'));
        static::deleting(fn () => throw new LogicException('Finding history cannot be deleted.'));
    }

    public function finding(): BelongsTo
    {
        return $this->belongsTo(Finding::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_id');
    }
}
