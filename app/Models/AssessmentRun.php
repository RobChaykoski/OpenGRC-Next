<?php

namespace App\Models;

use App\Enums\AssessmentRunStatus;
use App\Enums\AssessmentTriggerType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * A reproducible envelope around one run of the assessment engine (ADR 0072).
 *
 * A run freezes the scope, evidence cutoff, selected evidence manifest hash
 * and rule bundle version; the individual ControlValidation rows record the
 * conclusions produced under that envelope.
 */
class AssessmentRun extends Model
{
    protected $fillable = [
        'profile',
        'scope',
        'started_at',
        'completed_at',
        'engine_version',
        'policy_bundle_version',
        'evidence_cutoff_at',
        'input_manifest_hash',
        'execution_status',
        'trigger_type',
        'error',
        'initiated_by_type',
        'initiated_by_id',
    ];

    protected $casts = [
        'scope' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'evidence_cutoff_at' => 'datetime',
        'execution_status' => AssessmentRunStatus::class,
        'trigger_type' => AssessmentTriggerType::class,
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Assessment runs are historical records and cannot be deleted.'));
    }

    public function validations(): HasMany
    {
        return $this->hasMany(ControlValidation::class, 'assessment_run_id');
    }

    public function initiatedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function isCompleted(): bool
    {
        return $this->execution_status === AssessmentRunStatus::Completed;
    }
}
