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
        $systemInfo = null;
        $resources = null;
        $interfaceStatistics = null;
        $gateways = null;
        $gatewaySummary = null;
        $routes = null;
        $arp = null;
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

        try {
            $infoPayload = $this->get($client, '/api/diagnostics/system/system_information');
            $versions = is_array($infoPayload['versions'] ?? null)
                ? array_values(array_filter($infoPayload['versions'], 'is_string'))
                : [];
            $systemInfo = ['versions' => array_slice($versions, 0, 10)];
        } catch (Throwable $exception) {
            $errors['system_information'] = mb_substr($exception->getMessage(), 0, 160);
        }

        try {
            $resourcesPayload = $this->get($client, '/api/diagnostics/system/system_resources');
            $memory = is_array($resourcesPayload['memory'] ?? null) ? $resourcesPayload['memory'] : [];
            $total = is_numeric($memory['total'] ?? null) ? (float) $memory['total'] : null;
            $used = is_numeric($memory['used'] ?? null) ? (float) $memory['used'] : null;
            $resources = [
                'memory_total_bytes' => $total !== null ? (int) $total : null,
                'memory_used_bytes' => $used !== null ? (int) $used : null,
                'memory_used_percent' => $total !== null && $total > 0 && $used !== null
                    ? round($used / $total * 100, 1)
                    : null,
                'memory_available_percent' => $total !== null && $total > 0 && $used !== null
                    ? round(max(0, $total - $used) / $total * 100, 1)
                    : null,
            ];
        } catch (Throwable $exception) {
            $errors['system_resources'] = mb_substr($exception->getMessage(), 0, 160);
        }

        try {
            $statsPayload = $this->get($client, '/api/diagnostics/interface/get_interface_statistics');
            $stats = is_array($statsPayload['statistics'] ?? null) ? $statsPayload['statistics'] : [];
            $interfaceStatistics = [
                'count' => count($stats),
                'received_packets' => 0,
                'received_bytes' => 0,
                'received_errors' => 0,
                'sent_packets' => 0,
                'sent_bytes' => 0,
                'send_errors' => 0,
                'dropped_packets' => 0,
                'collisions' => 0,
                'error_total' => 0,
                'interfaces' => [],
            ];

            foreach (array_slice(array_values($stats), 0, 50) as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $receivedPackets = is_numeric($item['received-packets'] ?? null) ? (int) $item['received-packets'] : 0;
                $receivedBytes = is_numeric($item['received-bytes'] ?? null) ? (int) $item['received-bytes'] : 0;
                $sentPackets = is_numeric($item['sent-packets'] ?? null) ? (int) $item['sent-packets'] : 0;
                $sentBytes = is_numeric($item['sent-bytes'] ?? null) ? (int) $item['sent-bytes'] : 0;
                $receivedErrors = is_numeric($item['received-errors'] ?? null) ? (int) $item['received-errors'] : 0;
                $sendErrors = is_numeric($item['send-errors'] ?? null) ? (int) $item['send-errors'] : 0;
                $dropped = is_numeric($item['dropped-packets'] ?? null) ? (int) $item['dropped-packets'] : 0;
                $collisions = is_numeric($item['collisions'] ?? null) ? (int) $item['collisions'] : 0;

                $interfaceStatistics['received_packets'] += $receivedPackets;
                $interfaceStatistics['received_bytes'] += $receivedBytes;
                $interfaceStatistics['received_errors'] += $receivedErrors;
                $interfaceStatistics['sent_packets'] += $sentPackets;
                $interfaceStatistics['sent_bytes'] += $sentBytes;
                $interfaceStatistics['send_errors'] += $sendErrors;
                $interfaceStatistics['dropped_packets'] += $dropped;
                $interfaceStatistics['collisions'] += $collisions;
                $interfaceStatistics['error_total'] += $receivedErrors + $sendErrors + $dropped + $collisions;

                $interfaceStatistics['interfaces'][] = [
                    'name' => $this->string($item['name'] ?? null),
                    'flags' => $this->string($item['flags'] ?? null),
                    'mtu' => is_numeric($item['mtu'] ?? null) ? (int) $item['mtu'] : null,
                    'received_packets' => $receivedPackets,
                    'received_bytes' => $receivedBytes,
                    'received_errors' => $receivedErrors,
                    'sent_packets' => $sentPackets,
                    'sent_bytes' => $sentBytes,
                    'send_errors' => $sendErrors,
                    'dropped_packets' => $dropped,
                    'collisions' => $collisions,
                ];
            }
        } catch (Throwable $exception) {
            $errors['interface_statistics'] = mb_substr($exception->getMessage(), 0, 160);
        }

        try {
            $gatewayPayload = $this->get($client, '/api/routes/gateway/status');
            $items = is_array($gatewayPayload['items'] ?? null) ? $gatewayPayload['items'] : [];
            $gateways = [];
            $online = 0;
            $down = 0;
            $maxLoss = null;
            $maxDelay = null;
            $maxStddev = null;

            foreach (array_slice($items, 0, 20) as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $label = $this->string($item['status_translated'] ?? null);
                $status = $this->string($item['status'] ?? null);
                $normalized = strtolower($label ?? $status ?? '');
                $isOnline = str_contains($normalized, 'online')
                    || in_array($normalized, ['none', 'up', 'ok', 'healthy'], true);

                if ($isOnline) {
                    $online++;
                } else {
                    $down++;
                }

                $loss = is_numeric($item['loss'] ?? null) ? (float) $item['loss'] : null;
                $delay = is_numeric($item['delay'] ?? null) ? (float) $item['delay'] : null;
                $stddev = is_numeric($item['stddev'] ?? null) ? (float) $item['stddev'] : null;

                if ($loss !== null && ($maxLoss === null || $loss > $maxLoss)) {
                    $maxLoss = $loss;
                }
                if ($delay !== null && ($maxDelay === null || $delay > $maxDelay)) {
                    $maxDelay = $delay;
                }
                if ($stddev !== null && ($maxStddev === null || $stddev > $maxStddev)) {
                    $maxStddev = $stddev;
                }

                $gateways[] = [
                    'name' => $this->string($item['name'] ?? null),
                    'status' => $status,
                    'status_label' => $label,
                    'online' => $isOnline,
                    'loss' => $this->string($item['loss'] ?? null),
                    'delay' => $this->string($item['delay'] ?? null),
                    'stddev' => $this->string($item['stddev'] ?? null),
                ];
            }

            $gatewaySummary = [
                'total' => count($gateways),
                'online' => $online,
                'down' => $down,
                'max_loss_percent' => $maxLoss,
                'max_delay_ms' => $maxDelay,
                'max_stddev_ms' => $maxStddev,
            ];
        } catch (Throwable $exception) {
            $errors['gateways'] = mb_substr($exception->getMessage(), 0, 160);
        }

        try {
            $routePayload = $this->get($client, '/api/diagnostics/interface/get_routes');
            $routeRows = is_array($routePayload) ? $routePayload : [];
            $defaultRoutes = 0;

            foreach ($routeRows as $route) {
                $destination = is_array($route) ? $this->string($route['destination'] ?? null) : null;

                if ($destination !== null && in_array($destination, ['0.0.0.0/1', '128.0.0.0/1', '::/1', '8000::/1', 'default'], true)) {
                    $defaultRoutes++;
                }
            }

            $routes = ['total' => count($routeRows), 'default_routes' => $defaultRoutes];
        } catch (Throwable $exception) {
            $errors['routes'] = mb_substr($exception->getMessage(), 0, 160);
        }

        try {
            $arpPayload = $this->get($client, '/api/diagnostics/interface/get_arp');
            $arpRows = is_array($arpPayload) ? $arpPayload : [];
            $expired = 0;
            $permanent = 0;

            foreach ($arpRows as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                if ($this->bool($entry['expired'] ?? false)) {
                    $expired++;
                }
                if ($this->bool($entry['permanent'] ?? false)) {
                    $permanent++;
                }
            }

            $arp = ['total' => count($arpRows), 'expired' => $expired, 'permanent' => $permanent];
        } catch (Throwable $exception) {
            $errors['arp'] = mb_substr($exception->getMessage(), 0, 160);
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
                'system_information' => $systemInfo,
                'resources' => $resources,
                'interfaces' => $interfaces,
                'interface_statistics' => $interfaceStatistics,
                'gateways' => $gateways,
                'gateway_summary' => $gatewaySummary,
                'routes' => $routes,
                'arp' => $arp,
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
