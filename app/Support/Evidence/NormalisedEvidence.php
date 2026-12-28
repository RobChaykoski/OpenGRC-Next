<?php

namespace App\Support\Evidence;

use App\Enums\ControlStatus;
use App\Enums\DocumentClassification;
use App\Enums\EvidenceIntegrityStatus;
use App\Enums\EvidenceProvenanceStatus;
use App\Enums\EvidenceQualityStatus;
use Carbon\CarbonImmutable;

/**
 * One vendor-neutral measurement produced by a connector (ADR 0009).
 *
 * The connector names the asset and control by their OpenGRC identifiers. The
 * ingestor resolves them to rows; an unresolved reference stays null rather
 * than guessing.
 */
final readonly class NormalisedEvidence
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $externalId,
        public string $evidenceType,
        public ControlStatus $status,
        public CarbonImmutable $collectedAt,
        public array $payload = [],
        public ?string $assetIdentifier = null,
        public ?string $controlIdentifier = null,
        public ?string $clientId = null,
        public ?CarbonImmutable $observedAt = null,
        public EvidenceProvenanceStatus $provenanceStatus = EvidenceProvenanceStatus::Direct,
        public EvidenceQualityStatus $qualityStatus = EvidenceQualityStatus::Valid,
        public EvidenceIntegrityStatus $integrityStatus = EvidenceIntegrityStatus::Verified,
        public DocumentClassification $classification = DocumentClassification::Internal,
        public ?int $retentionPolicyId = null,
        public ?int $supersedesId = null,
    ) {}
}
