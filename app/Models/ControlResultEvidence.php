<?php

namespace App\Models;

use App\Enums\ControlResultEvidenceRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Typed link between a control result and one piece of evidence (ADR 0072).
 *
 * The same evidence can support one conclusion and provide context for
 * another; the role records why the evidence is attached.
 */
class ControlResultEvidence extends Model
{
    protected $fillable = [
        'control_validation_id',
        'evidence_record_id',
        'role',
        'rationale',
    ];

    protected $casts = [
        'role' => ControlResultEvidenceRole::class,
    ];

    public function controlValidation(): BelongsTo
    {
        return $this->belongsTo(ControlValidation::class, 'control_validation_id');
    }

    public function evidenceRecord(): BelongsTo
    {
        return $this->belongsTo(EvidenceRecord::class, 'evidence_record_id');
    }
}
