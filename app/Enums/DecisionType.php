<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DecisionType: string implements HasColor, HasLabel
{
    case FindingAccepted = 'finding_accepted';
    case FindingRejected = 'finding_rejected';
    case RiskAccepted = 'risk_accepted';
    case ExceptionApproved = 'exception_approved';
    case RemediationApproved = 'remediation_approved';
    case EvidenceExcluded = 'evidence_excluded';
    case AssessmentOverridden = 'assessment_overridden';
    case LegalHoldAuthorized = 'legal_hold_authorized';

    public function getLabel(): string
    {
        return match ($this) {
            self::FindingAccepted => 'Finding accepted',
            self::FindingRejected => 'Finding rejected',
            self::RiskAccepted => 'Risk accepted',
            self::ExceptionApproved => 'Exception approved',
            self::RemediationApproved => 'Remediation approved',
            self::EvidenceExcluded => 'Evidence excluded',
            self::AssessmentOverridden => 'Assessment overridden',
            self::LegalHoldAuthorized => 'Legal hold authorized',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::FindingAccepted, self::RiskAccepted, self::ExceptionApproved => 'warning',
            self::FindingRejected => 'gray',
            self::RemediationApproved => 'success',
            self::EvidenceExcluded => 'danger',
            self::AssessmentOverridden => 'danger',
            self::LegalHoldAuthorized => 'info',
        };
    }
}
