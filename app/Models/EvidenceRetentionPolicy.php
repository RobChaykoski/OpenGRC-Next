<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named retention rule for evidence records and artifacts (ADR 0072).
 *
 * Enforcement itself is a scheduled job outside request paths; this model is
 * the policy reference that evidence points at.
 */
class EvidenceRetentionPolicy extends Model
{
    protected $fillable = [
        'name',
        'description',
        'retention_days',
        'start_event',
        'disposal_method',
        'legal_hold_precedence',
        'is_active',
        'effective_from',
        'owner_id',
    ];

    protected $casts = [
        'retention_days' => 'integer',
        'legal_hold_precedence' => 'boolean',
        'is_active' => 'boolean',
        'effective_from' => 'date',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function evidenceRecords(): HasMany
    {
        return $this->hasMany(EvidenceRecord::class, 'retention_policy_id');
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(EvidenceArtifact::class, 'retention_policy_id');
    }

    public function deletionJobs(): HasMany
    {
        return $this->hasMany(DeletionJob::class, 'policy_id');
    }
}
