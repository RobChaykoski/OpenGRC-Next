<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Retires one external evidence identifier without altering the immutable
 * evidence ledger. Validation skips retired identifiers; historical records
 * stay available for audit.
 */
class EvidenceRetirement extends Model
{
    protected $fillable = [
        'source_id',
        'external_id',
        'reason',
        'retired_by_id',
        'retired_at',
    ];

    protected $casts = [
        'retired_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<EvidenceSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(EvidenceSource::class, 'source_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function retiredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retired_by_id');
    }
}
