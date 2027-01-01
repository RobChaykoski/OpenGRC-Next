<?php

namespace App\Services\Detection;

use App\Filament\Resources\ControlResource;
use App\Filament\Resources\EvidenceRecordResource;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Read-only detection assurance view data.
 *
 * Combines the live behavioural detection scorecard (ADR 0081), the latest
 * metadata-only validation snapshots, and the latest ransomware posture
 * snapshot with its deterministic SI-4 validation. Nothing is hardcoded: every
 * value comes from the evidence ledger or the validation tables, and missing
 * data remains null/Unknown.
 */
final class DetectionPostureOverview
{
    public const RANSOMWARE_EVIDENCE_TYPE = 'ransomware-posture';

    public const RANSOMWARE_PACK = 'ransomware-posture';

    public function __construct(private readonly BehaviouralDetectionMetrics $metrics) {}

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        return [
            'report' => $this->metrics->calculate(),
            'tests' => $this->latestTests(),
            'posture' => $this->ransomwarePosture(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function latestTests(): array
    {
        $ranked = EvidenceRecord::query()
            ->select('id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY external_id ORDER BY collected_at DESC, id DESC) as latest_rank')
            ->where('evidence_type', BehaviouralDetectionMetrics::EVIDENCE_TYPE);

        $latestIds = EvidenceRecord::query()
            ->fromSub($ranked, 'ranked_evidence')
            ->where('latest_rank', 1)
            ->pluck('id');

        return EvidenceRecord::query()
            ->whereIn('id', $latestIds)
            ->with('source:id,name')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (EvidenceRecord $record): array {
                $payload = is_array($record->payload) ? $record->payload : [];
                $schemaOk = ($payload['schema'] ?? null) === BehaviouralDetectionMetrics::SCHEMA;
                $test = is_array($payload['test'] ?? null) ? $payload['test'] : [];
                $telemetry = is_array($payload['telemetry'] ?? null) ? $payload['telemetry'] : [];
                $detection = is_array($payload['detection'] ?? null) ? $payload['detection'] : [];
                $investigation = is_array($payload['investigation'] ?? null) ? $payload['investigation'] : [];
                $response = is_array($payload['response'] ?? null) ? $payload['response'] : [];
                $context = is_array($telemetry['context'] ?? null) ? $telemetry['context'] : [];
                $dimensions = [];

                foreach (BehaviouralDetectionMetrics::CONTEXT_DIMENSIONS as $dimension) {
                    $dimensions[$dimension] = ($context[$dimension] ?? null) === true;
                }

                $ruleIds = is_array($detection['ruleIds'] ?? null)
                    ? array_values(array_filter($detection['ruleIds'], 'is_string'))
                    : [];
                $latency = $detection['latencySeconds'] ?? null;

                return [
                    'id' => (int) $record->getKey(),
                    'external_id' => (string) $record->external_id,
                    'schema_ok' => $schemaOk,
                    'behaviour_id' => (string) ($test['behaviourId'] ?? ''),
                    'framework' => (string) ($test['framework'] ?? ''),
                    'test_source' => (string) ($test['source'] ?? ''),
                    'result' => $schemaOk ? (string) ($detection['result'] ?? 'unknown') : 'unknown',
                    'latency_seconds' => is_numeric($latency) ? (float) $latency : null,
                    'rule_ids' => $ruleIds,
                    'decision' => (string) ($investigation['decision'] ?? ''),
                    'decision_correct' => $investigation['decisionCorrect'] ?? null,
                    'context' => $dimensions,
                    'context_complete' => $context !== [] && ! in_array(false, $dimensions, true),
                    'containment_attempted' => ($response['containmentAttempted'] ?? null) === true,
                    'containment_result' => (string) ($response['containmentResult'] ?? 'unknown'),
                    'containment_verified' => ($response['containmentVerified'] ?? null) === true,
                    'collected_at' => $record->collected_at,
                    'evidence_url' => EvidenceRecordResource::getUrl('view', ['record' => $record], panel: 'app'),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function ransomwarePosture(): ?array
    {
        /** @var EvidenceRecord|null $record */
        $record = EvidenceRecord::query()
            ->with('control:id,code,title')
            ->where('evidence_type', self::RANSOMWARE_EVIDENCE_TYPE)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();

        if (! $record instanceof EvidenceRecord) {
            return null;
        }

        $payload = is_array($record->payload) ? $record->payload : [];

        /** @var ControlValidationRule|null $rule */
        $rule = ControlValidationRule::query()
            ->get()
            ->first(fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'pack') === self::RANSOMWARE_PACK);

        /** @var ControlValidation|null $validation */
        $validation = $rule instanceof ControlValidationRule
            ? ControlValidation::query()
                ->where('rule_id', $rule->getKey())
                ->orderByDesc('evaluated_at')
                ->orderByDesc('id')
                ->first()
            : null;

        $checks = is_array($validation?->result['checks'] ?? null) ? $validation->result['checks'] : [];
        $passed = collect($checks)->where('result', 'passed')->count();
        $statusColor = $validation?->status?->getColor();

        return [
            'evidence_id' => (int) $record->getKey(),
            'external_id' => (string) $record->external_id,
            'evidence_url' => EvidenceRecordResource::getUrl('view', ['record' => $record], panel: 'app'),
            'captured_at' => $this->carbonOrNull($payload['capturedAt'] ?? null) ?? $record->collected_at,
            'received_at' => $record->collected_at,
            'control_code' => (string) ($record->control?->code ?? ''),
            'control_url' => $record->control !== null
                ? ControlResource::getUrl('view', ['record' => $record->control], panel: 'app')
                : null,
            'canary' => [
                'configured' => $this->intOrNull(data_get($payload, 'canary.filesConfigured')),
                'intact' => $this->intOrNull(data_get($payload, 'canary.filesIntact')),
                'missing' => $this->intOrNull(data_get($payload, 'canary.filesMissing')),
                'modified' => $this->intOrNull(data_get($payload, 'canary.filesModified')),
                'fim_realtime' => $this->boolOrNull(data_get($payload, 'canary.fimRealtime')),
                'endpoint_agents' => $this->intOrNull(data_get($payload, 'canary.endpointAgents')),
                'last_triggered_at' => $this->stringOrNull(data_get($payload, 'canary.lastTriggeredAt')),
            ],
            'sensors' => [
                'total' => $this->intOrNull(data_get($payload, 'sensors.agentsTotal')),
                'active' => $this->intOrNull(data_get($payload, 'sensors.agentsActive')),
                'coverage_percent' => $this->floatOrNull(data_get($payload, 'sensors.activeCoveragePercent')),
            ],
            'opnsense' => [
                'agent_active' => $this->boolOrNull(data_get($payload, 'opnsense.agentActive')),
                'agents_active' => $this->intOrNull(data_get($payload, 'opnsense.agentsActive')),
                'filterlog_recent' => $this->intOrNull(data_get($payload, 'opnsense.filterlogEventsRecent')),
                'filterlog_last_at' => $this->stringOrNull(data_get($payload, 'opnsense.filterlogLastEventAt')),
            ],
            'backup' => [
                'proxmox_available' => $this->boolOrNull(data_get($payload, 'backup.proxmoxAvailable')),
                'last_status_ok' => $this->boolOrNull(data_get($payload, 'backup.lastStatusOk')),
                'job_status_ok' => $this->boolOrNull(data_get($payload, 'backup.jobStatusOk')),
                'stale' => $this->boolOrNull(data_get($payload, 'backup.stale')),
                'coverage_percent' => $this->floatOrNull(data_get($payload, 'backup.coveragePercent')),
                'retention_days' => $this->intOrNull(data_get($payload, 'backup.retentionDays')),
                'last_backup_age_hours' => $this->floatOrNull(data_get($payload, 'backup.lastBackupAgeHours')),
                'tamper_protected' => $this->boolOrNull(data_get($payload, 'backup.tamperProtected')),
                'restore_verified' => $this->boolOrNull(data_get($payload, 'backup.restoreVerified')),
                'restore_verified_age_hours' => $this->floatOrNull(data_get($payload, 'backup.restoreVerifiedAgeHours')),
                'restore_verified_at' => $this->stringOrNull(data_get($payload, 'backup.restoreVerifiedAt')),
            ],
            'rule_version' => $rule?->version,
            'validation' => $validation instanceof ControlValidation ? [
                'id' => (int) $validation->getKey(),
                'status' => $validation->status?->value,
                'status_label' => $validation->status?->getLabel() ?? __('detection.unknown'),
                'status_color' => is_string($statusColor) ? $statusColor : 'gray',
                'evaluated_at' => $validation->evaluated_at,
                'checks_passed' => $passed,
                'checks_total' => count($checks),
            ] : null,
        ];
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function boolOrNull(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function carbonOrNull(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
