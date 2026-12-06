<?php

namespace App\Services\Patch;

use App\Services\Stig\XmlLoader;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;

/**
 * Parse a Nessus `.nessus` export into per-host patch facts.
 *
 * The export is XML from a scanner, so it goes through the same untrusted-input
 * boundary as a STIG checklist. Only counts and plugin identifiers are kept;
 * plugin descriptions, output and solution text stay in the archived file.
 */
final class NessusParser
{
    /** @var array<int, string> */
    private const SEVERITIES = [
        0 => 'info',
        1 => 'low',
        2 => 'medium',
        3 => 'high',
        4 => 'critical',
    ];

    public function __construct(protected XmlLoader $loader) {}

    /**
     * @return array{
     *     report: string,
     *     hosts: list<array{
     *         hostname: string,
     *         ip: ?string,
     *         fqdn: ?string,
     *         os: ?string,
     *         captured_at: CarbonImmutable|null,
     *         items: int,
     *         counts: array{info: int, low: int, medium: int, high: int, critical: int},
     *         plugins: array{medium: list<string>, high: list<string>, critical: list<string>}
     *     }>
     * }
     */
    public function parse(string $xml): array
    {
        $document = $this->loader->load(
            $xml,
            'Nessus scan',
            (int) config('patch.max_bytes', 100 * 1024 * 1024),
        );

        $root = strtolower($document->getName());

        if (! in_array($root, ['nessusclientdata_v2', 'nessusclientdata'], true)) {
            throw new InvalidArgumentException('The file is not a Nessus export: the root element is not NessusClientData_v2.');
        }

        $report = trim((string) ($document->Report['name'] ?? ''));
        $hosts = [];

        foreach ($document->Report->ReportHost ?? [] as $node) {
            $properties = [];
            $name = trim((string) $node['name']);

            foreach ($node->HostProperties->tag ?? [] as $tag) {
                $key = strtolower(trim((string) $tag['name']));

                if ($key !== '') {
                    $properties[$key] = trim((string) $tag);
                }
            }

            $hostname = $name !== ''
                ? $name
                : ($properties['host-fqdn'] ?? $properties['host-ip'] ?? '');

            if ($hostname === '') {
                continue;
            }

            $counts = ['info' => 0, 'low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0];
            $plugins = ['medium' => [], 'high' => [], 'critical' => []];
            $items = 0;

            foreach ($node->ReportItem ?? [] as $item) {
                $items++;
                $key = self::SEVERITIES[$this->severity($item)] ?? 'info';
                $counts[$key]++;

                if (array_key_exists($key, $plugins) && count($plugins[$key]) < 200) {
                    $id = trim((string) $item['pluginID']);

                    if ($id !== '') {
                        $plugins[$key][] = $id;
                    }
                }
            }

            // A host with no items is still a clean result, not a missing one.
            $hosts[] = [
                'hostname' => $hostname,
                'ip' => $this->text($properties['host-ip'] ?? null),
                'fqdn' => $this->text($properties['host-fqdn'] ?? null),
                'os' => $this->text($properties['operating-system'] ?? null),
                'captured_at' => $this->capturedAt(
                    $properties['host-end']
                        ?? $properties['host_end']
                        ?? $properties['host-start']
                        ?? $properties['host_start']
                        ?? null
                ),
                'items' => $items,
                'counts' => $counts,
                'plugins' => $plugins,
            ];
        }

        if ($hosts === []) {
            throw new InvalidArgumentException('The Nessus export contains no ReportHost with a host name.');
        }

        return ['report' => $report, 'hosts' => $hosts];
    }

    private function severity(SimpleXMLElement $item): int
    {
        $severity = trim((string) ($item['severity'] ?? ''));

        if ($severity !== '' && ctype_digit($severity) && (int) $severity <= 4) {
            return (int) $severity;
        }

        return match (strtolower(trim((string) ($item->risk_factor ?? '')))) {
            'critical' => 4,
            'high' => 3,
            'medium' => 2,
            'low' => 1,
            default => 0,
        };
    }

    private function capturedAt(?string $value): ?CarbonImmutable
    {
        $value = $this->text($value);

        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function text(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
