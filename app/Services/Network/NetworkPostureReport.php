<?php

namespace App\Services\Network;

use App\Enums\ControlStatus;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The device view behind the network posture page.
 *
 * One row per device from its latest `network-posture` record. A failing check
 * is the latest validation for that rule and device, not an old result: a fixed
 * device leaves the failure list. The report never turns a missing fact into a
 * pass.
 */
final class NetworkPostureReport
{
    /**
     * The collector is run on change or on a schedule chosen by the operator.
     * Seven days is a freshness boundary, not a compliance score.
     */
    public const FRESH_FOR_DAYS = 7;

    public function __construct(private readonly NetworkConfigBaselineService $baselines) {}

    /**
     * @return array{
     *     devices: list<array<string, mixed>>,
     *     failures: list<array<string, mixed>>,
     *     summary: array<string, mixed>
     * }
     */
    public function build(): array
    {
        $latest = $this->latestValidationPerUnitAndRule();
        $records = $this->latestRecords();

        $devices = $records
            ->map(fn (EvidenceRecord $record): array => $this->deviceRow($record, $latest))
            ->values()
            ->all();

        $failures = $this->failureRows($latest);

        return [
            'devices' => $devices,
            'failures' => $failures,
            'firmware' => $this->firmware(),
            'summary' => $this->summary($devices, $failures),
        ];
    }

    /**
     * Latest OPNsense firmware status evidence, when the read-only connector has
     * collected it. It is independent from config.xml posture captures.
     *
     * @return array<string, mixed>|null
     */
    private function firmware(): ?array
    {
        $record = EvidenceRecord::query()
            ->where('evidence_type', 'opnsense-firmware')
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->first();

        if ($record === null) {
            return null;
        }

        $payload = is_array($record->payload) ? $record->payload : [];

        return [
            'status' => $record->status?->value ?? 'unknown',
            'status_label' => $record->status?->getLabel() ?? 'Unknown',
            'version' => $this->string($payload['product_version'] ?? null),
            'series' => $this->string($payload['product_series'] ?? null),
            'os_version' => $this->string($payload['os_version'] ?? null),
            'connection' => $this->string($payload['connection'] ?? null),
            'repository' => $this->string($payload['repository'] ?? null),
            'upgrade_count' => (int) ($payload['upgrade_package_count'] ?? 0),
            'new_count' => (int) ($payload['new_package_count'] ?? 0),
            'needs_reboot' => (bool) ($payload['needs_reboot'] ?? false),
            'status_message' => $this->string($payload['status_message'] ?? null),
            'system' => is_array($payload['system'] ?? null) ? $payload['system'] : null,
            'interfaces' => is_array($payload['interfaces'] ?? null) ? [
                'total' => (int) ($payload['interfaces']['total'] ?? 0),
                'up' => (int) ($payload['interfaces']['up'] ?? 0),
                'down' => (int) ($payload['interfaces']['down'] ?? 0),
                'enabled' => (int) ($payload['interfaces']['enabled'] ?? 0),
            ] : null,
            'resources' => is_array($payload['resources'] ?? null) ? $payload['resources'] : null,
            'interface_statistics' => is_array($payload['interface_statistics'] ?? null) ? [
                'count' => (int) ($payload['interface_statistics']['count'] ?? 0),
                'received_packets' => (int) ($payload['interface_statistics']['received_packets'] ?? 0),
                'received_bytes' => (int) ($payload['interface_statistics']['received_bytes'] ?? 0),
                'sent_packets' => (int) ($payload['interface_statistics']['sent_packets'] ?? 0),
                'sent_bytes' => (int) ($payload['interface_statistics']['sent_bytes'] ?? 0),
                'errors' => (int) ($payload['interface_statistics']['received_errors'] ?? 0)
                    + (int) ($payload['interface_statistics']['send_errors'] ?? 0)
                    + (int) ($payload['interface_statistics']['dropped_packets'] ?? 0)
                    + (int) ($payload['interface_statistics']['collisions'] ?? 0),
            ] : null,
            'gateways' => is_array($payload['gateways'] ?? null) ? $payload['gateways'] : null,
            'routes' => is_array($payload['routes'] ?? null) ? $payload['routes'] : null,
            'arp' => is_array($payload['arp'] ?? null) ? $payload['arp'] : null,
            'errors' => is_array($payload['errors'] ?? null) ? $payload['errors'] : [],
            'last_check' => $this->string($payload['last_check'] ?? null),
            'collected_at' => $record->collected_at !== null
                ? CarbonImmutable::instance($record->collected_at)
                : null,
        ];
    }

    /**
     * @return Collection<int, EvidenceRecord>
     */
    private function latestRecords(): Collection
    {
        return EvidenceRecord::query()
            ->where('evidence_type', NetworkPostureIngestor::EVIDENCE_TYPE)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (EvidenceRecord $record): string => $record->external_id ?: 'record:'.$record->getKey());
    }

    /**
     * Latest validation per (device, rule). A rule version that was replaced is
     * history and does not drive the page.
     *
     * @return array<string, array<int, ControlValidation>>
     */
    private function latestValidationPerUnitAndRule(): array
    {
        $rules = ControlValidationRule::query()
            ->where('enabled', true)
            ->get()
            ->filter(fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'match.evidence_type') === NetworkPostureIngestor::EVIDENCE_TYPE);

        if ($rules->isEmpty()) {
            return [];
        }

        $validations = ControlValidation::query()
            ->whereIn('rule_id', $rules->pluck('id')->all())
            ->orderBy('evaluated_at')
            ->orderBy('id')
            ->get();

        $latest = [];

        foreach ($validations as $validation) {
            $unit = is_string($validation->asset_identifier) && $validation->asset_identifier !== ''
                ? $validation->asset_identifier
                : ($validation->asset_id !== null ? 'asset:'.$validation->asset_id : null);

            if ($unit === null) {
                continue;
            }

            $latest[$unit][(int) $validation->rule_id] = $validation;
        }

        return $latest;
    }

    /**
     * @param  array<string, array<int, ControlValidation>>  $latest
     * @return array<string, mixed>
     */
    private function deviceRow(EvidenceRecord $record, array $latest): array
    {
        $payload = is_array($record->payload) ? $record->payload : [];
        $identity = is_array($payload['identity'] ?? null) ? $payload['identity'] : [];
        $facts = is_array($payload['facts'] ?? null) ? $payload['facts'] : [];
        $collection = is_array($payload['collection'] ?? null) ? $payload['collection'] : [];

        $capturedAt = $record->collected_at !== null
            ? CarbonImmutable::instance($record->collected_at)
            : null;

        $collectors = [];
        $unreadable = [];

        foreach ($collection as $name => $entry) {
            $status = is_array($entry) ? ($entry['status'] ?? null) : null;
            $collectors[(string) $name] = is_string($status) ? $status : null;

            if ($status !== 'ok') {
                $unreadable[] = (string) $name;
            }
        }

        $unit = (string) $record->external_id;
        $failing = count(array_filter(
            $latest[$unit] ?? [],
            fn (ControlValidation $validation): bool => $validation->status === ControlStatus::Failed,
        ));

        $configHash = $this->string(data_get($payload, 'config.hash'));
        $baseline = $this->baselines->forExternalId($unit);

        return [
            'identifier' => $this->identifier($payload, $unit),
            'externalId' => $unit,
            'assetId' => $record->asset_id,
            'vendor' => $this->string($identity['vendor'] ?? null),
            'osVersion' => $this->string(data_get($facts, 'firmware.version'))
                ?? $this->string($identity['osVersion'] ?? null),
            'capturedAt' => $capturedAt,
            'fresh' => $capturedAt !== null && $capturedAt->gte(CarbonImmutable::now()->subDays(self::FRESH_FOR_DAYS)),
            'configChangedAt' => $this->date(data_get($payload, 'config.lastChangedAt')),
            'configHash' => $configHash,
            'drift' => $this->baselines->drift($configHash, $baseline),
            'baselineApprovedAt' => $baseline?->approved_at,
            'reachable' => (bool) ($payload['reachable'] ?? true),
            'collectors' => $collectors,
            'unreadable' => $unreadable,
            'failing' => $failing,
        ];
    }

    /**
     * @param  array<string, array<int, ControlValidation>>  $latest
     * @return list<array<string, mixed>>
     */
    private function failureRows(array $latest): array
    {
        $ruleIds = [];

        foreach ($latest as $rulesForUnit) {
            foreach ($rulesForUnit as $ruleId => $validation) {
                if ($validation->status === ControlStatus::Failed) {
                    $ruleIds[$ruleId] = true;
                }
            }
        }

        if ($ruleIds === []) {
            return [];
        }

        $rules = ControlValidationRule::query()
            ->with('control')
            ->whereIn('id', array_keys($ruleIds))
            ->get()
            ->keyBy('id');

        $rows = [];

        foreach ($latest as $unit => $rulesForUnit) {
            foreach ($rulesForUnit as $ruleId => $validation) {
                if ($validation->status !== ControlStatus::Failed) {
                    continue;
                }

                $rule = $rules->get($ruleId);

                $rows[$ruleId] ??= [
                    'ruleId' => $ruleId,
                    'check' => $this->string(data_get($rule?->definition, 'check')),
                    'title' => $this->string(data_get($rule?->definition, 'title')) ?? 'Check',
                    'control' => $this->string($rule?->control?->getAttribute('code')),
                    'severity' => $rule?->severity?->value,
                    'devices' => [],
                ];

                $rows[$ruleId]['devices'][] = $this->unitLabel($unit);
            }
        }

        $rows = array_values($rows);

        usort($rows, fn (array $left, array $right): int => count($right['devices']) <=> count($left['devices']));

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $devices
     * @param  list<array<string, mixed>>  $failures
     * @return array<string, mixed>
     */
    private function summary(array $devices, array $failures): array
    {
        $fresh = count(array_filter($devices, fn (array $device): bool => $device['fresh'] === true));
        $unreachable = count(array_filter($devices, fn (array $device): bool => $device['reachable'] === false));
        $failingDevices = count(array_filter($devices, fn (array $device): bool => $device['failing'] > 0));
        $drifting = count(array_filter($devices, fn (array $device): bool => $device['drift'] === true));
        $unbaselined = count(array_filter($devices, fn (array $device): bool => $device['drift'] === null));

        $unreadableByName = [];

        foreach ($devices as $device) {
            foreach ($device['unreadable'] as $name) {
                $unreadableByName[$name] = ($unreadableByName[$name] ?? 0) + 1;
            }
        }

        $latestCapturedAt = null;

        foreach ($devices as $device) {
            if ($device['capturedAt'] !== null
                && ($latestCapturedAt === null || $device['capturedAt']->gt($latestCapturedAt))) {
                $latestCapturedAt = $device['capturedAt'];
            }
        }

        return [
            'devices' => count($devices),
            'fresh' => $fresh,
            'stale' => count($devices) - $fresh,
            'unreachable' => $unreachable,
            'unreadableCollectors' => array_sum($unreadableByName),
            'unreadableByName' => $unreadableByName,
            'failingChecks' => count($failures),
            'failingDevices' => $failingDevices,
            'drifting' => $drifting,
            'unbaselined' => $unbaselined,
            'latestCapturedAt' => $latestCapturedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function identifier(array $payload, string $unit): string
    {
        $hostname = $this->string(data_get($payload, 'identity.hostname'));

        return $hostname ?? $this->unitLabel($unit);
    }

    private function unitLabel(string $unit): string
    {
        return str_starts_with($unit, 'network:') ? substr($unit, 8) : $unit;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
