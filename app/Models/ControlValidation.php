<?php

namespace App\Models;

use App\Enums\ControlResultFreshness;
use App\Enums\ControlStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The result of applying one rule version to the evidence at a point in time.
 * Results are kept so drift and regressions remain visible after a fix.
 */
class ControlValidation extends Model
{
    protected $fillable = [
        'control_id',
        'source_id',
        'asset_id',
        'asset_identifier',
        'evidence_record_id',
        'assessment_run_id',
        'rule_id',
        'rule_version',
        'status',
        'freshness_status',
        'result',
        'evaluated_at',
    ];

    protected $casts = [
        'status' => ControlStatus::class,
        'freshness_status' => ControlResultFreshness::class,
        'result' => 'array',
        'rule_version' => 'integer',
        'evaluated_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Control, $this>
     */
    public function control(): BelongsTo
    {
        return $this->belongsTo(Control::class, 'control_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(EvidenceSource::class, 'source_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    /**
     * @return BelongsTo<EvidenceRecord, $this>
     */
    public function evidenceRecord(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class, 'evidence_record_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(ControlValidationRule::class, 'rule_id');
    }

    /**
     * @return BelongsTo<AssessmentRun, $this>
     */
    public function assessmentRun(): BelongsTo
    {
        return $this->belongsTo(AssessmentRun::class, 'assessment_run_id');
    }

    /**
     * @return HasMany<ControlResultEvidence, $this>
     */
    public function evidenceLinks(): HasMany
    {
        return $this->hasMany(ControlResultEvidence::class, 'control_validation_id');
    }
}
