<?php

namespace App\Services\Evidence\Connectors;

use App\Contracts\EvidenceConnector;
use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceSource;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Read-only OPNsense firmware status connector.
 *
 * Uses a scoped API key/secret pair with Basic authentication. Only the
 * firmware status endpoint is read; no configuration, rules or write APIs are
 * called. The credential is stored in the encrypted evidence-source
 * configuration and is never returned to the browser or written to evidence.
 */
class OpnsenseConnector implements EvidenceConnector
{
    public const EVIDENCE_TYPE = 'opnsense-firmware';

    public const FIRMWARE_STATUS_PATH = '/api/core/firmware/status';

    public const SYSTEM_STATUS_PATH = '/api/core/system/status';

    public const INTERFACES_PATH = '/api/interfaces/overview/interfacesInfo';

    public function type(): EvidenceSourceType
    {
        return EvidenceSourceType::Opnsense;
    }

    public function collect(EvidenceSource $source): iterable
    {
        $client = $this->client($source);
        $payload = $this->get($client, self::FIRMWARE_STATUS_PATH);
        $capturedAt = CarbonImmutable::now()->utc();
        $configuration = is_array($source->configuration) ? $source->configuration : [];

        $version = $this->string($payload['product_version'] ?? null)
            ?? $this->string($payload['product']['product_version'] ?? null);
        $product = $this->string($payload['product_id'] ?? null)
            ?? $this->string($payload['product']['product_id'] ?? null)
            ?? 'opnsense';
        $series = $this->string($payload['product_series'] ?? null)
            ?? $this->string($payload['product']['product_series'] ?? null);
        $osVersion = $this->string($payload['os_version'] ?? null)
            ?? $this->string($payload['product']['product_check']['os_version'] ?? null);

        $connection = $this->string($payload['connection'] ?? null)
            ?? $this->string($payload['product']['product_check']['connection'] ?? null);
        $repository = $this->string($payload['repository'] ?? null)
            ?? $this->string($payload['product']['product_check']['repository'] ?? null);
        $statusMessage = $this->string($payload['status_msg'] ?? null);
        $firmwareStatus = $this->string($payload['status'] ?? null);

        $upgradePackages = array_values(array_filter(
            is_array($payload['upgrade_packages'] ?? null) ? $payload['upgrade_packages'] : [],
            fn (mixed $package): bool => is_string($package) && $package !== '',
        ));
        $newPackages = array_values(array_filter(
            is_array($payload['new_packages'] ?? null) ? $payload['new_packages'] : [],
            fn (mixed $package): bool => is_string($package) && $package !== '',
        ));

        $needsReboot = $this->bool($payload['needs_reboot'] ?? null)
            || $this->bool($payload['product']['product_check']['needs_reboot'] ?? null);
        $upgradeNeedsReboot = $this->bool($payload['upgrade_needs_reboot'] ?? null);

        $effective = $version !== null
            && $upgradePackages === []
            && ! $needsReboot
            && ! $upgradeNeedsReboot
            && ($connection === null || $connection === 'ok')
            && ($repository === null || $repository === 'ok')
            && ($firmwareStatus === null || in_array(strtolower($firmwareStatus), ['ok', 'success', 'none'], true));

        $system = null;
        $interfaces = null;
        $errors = [];

        try {
            $systemPayload = $this->get($client, self::SYSTEM_STATUS_PATH);
            $systemInfo = is_array($systemPayload['metadata']['system'] ?? null)
                ? $systemPayload['metadata']['system']
                : [];
            $systemCode = is_numeric($systemInfo['status'] ?? null) ? (int) $systemInfo['status'] : null;
            $system = [
                'title' => $this->string($systemInfo['title'] ?? null),
                'status' => $systemCode,
                'message' => $this->string($systemInfo['message'] ?? null),
                'ok' => $systemCode === 2,
            ];
        } catch (Throwable $exception) {
            $errors['system_status'] = mb_substr($exception->getMessage(), 0, 160);
        }

        try {
            $interfacePayload = $this->get($client, self::INTERFACES_PATH);
            $rows = is_array($interfacePayload['rows'] ?? null) ? $interfacePayload['rows'] : [];
            $interfaces = [
                'total' => (int) ($interfacePayload['total'] ?? count($rows)),
                'up' => 0,
                'down' => 0,
                'enabled' => 0,
                'details' => [],
            ];

            foreach (array_slice($rows, 0, 50) as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $status = strtolower($this->string($row['status'] ?? null) ?? 'unknown');
                $enabled = $this->bool($row['enabled'] ?? null) || ! array_key_exists('enabled', $row);
                $identifier = $this->string($row['identifier'] ?? null)
                    ?? $this->string($row['device'] ?? null)
                    ?? 'interface';

                if ($enabled) {
                    $interfaces['enabled']++;
                }

                if ($status === 'up') {
                    $interfaces['up']++;
                } else {
                    $interfaces['down']++;
                }

                $interfaces['details'][] = [
                    'identifier' => $identifier,
                    'description' => $this->string($row['description'] ?? null),
                    'status' => $status,
                    'enabled' => $enabled,
                    'link_type' => $this->string($row['link_type'] ?? null),
                    'mtu' => is_numeric($row['mtu'] ?? null) ? (int) $row['mtu'] : null,
                    'has_ipv4' => is_array($row['ipv4'] ?? null) && ($row['ipv4'] ?? []) !== [],
                    'has_ipv6' => is_array($row['ipv6'] ?? null) && ($row['ipv6'] ?? []) !== [],
                    'gateway_count' => is_array($row['gateways'] ?? null) ? count($row['gateways']) : 0,
                ];
            }
        } catch (Throwable $exception) {
            $errors['interfaces'] = mb_substr($exception->getMessage(), 0, 160);
        }

        if ($system !== null && ! $system['ok']) {
            $effective = false;
        }

        yield new NormalisedEvidence(
            externalId: 'opnsense:firmware',
            evidenceType: self::EVIDENCE_TYPE,
            status: $version === null ? ControlStatus::Unknown : ($effective ? ControlStatus::Effective : ControlStatus::Failed),
            collectedAt: $capturedAt,
            payload: [
                'source' => 'opnsense',
                'product' => $product,
                'product_version' => $version,
                'product_series' => $series,
                'os_version' => $osVersion,
                'connection' => $connection,
                'repository' => $repository,
                'status' => $firmwareStatus,
                'status_message' => $statusMessage,
                'needs_reboot' => $needsReboot,
                'upgrade_needs_reboot' => $upgradeNeedsReboot,
                'upgrade_package_count' => count($upgradePackages),
                'upgrade_packages' => array_slice($upgradePackages, 0, 100),
                'new_package_count' => count($newPackages),
                'new_packages' => array_slice($newPackages, 0, 100),
                'system' => $system,
                'interfaces' => $interfaces,
                'errors' => $errors,
                'last_check' => $this->string($payload['last_check'] ?? null)
                    ?? $this->string($payload['product']['product_check']['last_check'] ?? null),
                'capturedAt' => $capturedAt->toIso8601ZuluString(),
            ],
            assetIdentifier: is_string($configuration['asset_identifier'] ?? null)
                ? $configuration['asset_identifier']
                : 'OPNsense firewall',
            controlIdentifier: is_string($configuration['control_identifier'] ?? null)
                ? $configuration['control_identifier']
                : null,
        );
    }

    protected function client(EvidenceSource $source): PendingRequest
    {
        $configuration = is_array($source->configuration) ? $source->configuration : [];
        $baseUrl = $configuration['base_url'] ?? null;
        $key = $configuration['key'] ?? null;
        $secret = $configuration['secret'] ?? null;

        if (! is_string($baseUrl) || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('The OPNsense source needs a valid API base URL.');
        }

        if (! in_array(parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new InvalidArgumentException('The OPNsense base URL must use http or https.');
        }

        if (! is_string($key) || trim($key) === '' || ! is_string($secret) || trim($secret) === '') {
            throw new InvalidArgumentException('The OPNsense source needs an API key and secret.');
        }

        return Http::grcReadOnly($this->apiRoot($baseUrl))
            ->withBasicAuth(trim($key), trim($secret))
            ->acceptJson()
            ->timeout(max(1, min(120, (int) ($configuration['timeout'] ?? 15))))
            ->connectTimeout(5);
    }

    /**
     * @return array<string, mixed>
     */
    protected function get(PendingRequest $client, string $path): array
    {
        $payload = $client->get($path)->throw()->json();

        if (! is_array($payload)) {
            throw new InvalidArgumentException("OPNsense returned a non-object payload for {$path}.");
        }

        return $payload;
    }

    protected function apiRoot(string $baseUrl): string
    {
        $baseUrl = rtrim(trim($baseUrl), '/');

        return preg_replace('#/api$#i', '', $baseUrl) ?? $baseUrl;
    }

    protected function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
        }

        return false;
    }

    protected function string(mixed $value): ?string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }
}
