<?php

namespace App\Services\Stig;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;

/**
 * Parse one DISA STIG Viewer checklist (`.ckl`) into facts.
 *
 * The checklist is XML written by a workstation tool and moves between people,
 * so it is treated as untrusted input: no DTD, no external entities, no network
 * access, and a size cap before libxml sees the string. The parser returns the
 * benchmark identity, the asset identity and one row per check. It does not
 * return rule text, check content, fix text or finding details; those stay in
 * the file (ADR 0066).
 *
 * Status is a fact, not a verdict:
 *
 *   NotAFinding    -> not_a_finding   (a pass)
 *   Open           -> open            (a failure)
 *   Not_Applicable -> not_applicable  (excluded from the denominator)
 *   Not_Reviewed   -> not_reviewed    (unknown, never a pass)
 *   anything else  -> unknown         (reported, never guessed)
 */
final class CklParser
{
    public function __construct(protected XmlLoader $loader) {}

    /** @var array<string, string> */
    private const STATUSES = [
        'notafinding' => 'not_a_finding',
        'not_a_finding' => 'not_a_finding',
        'not a finding' => 'not_a_finding',
        'open' => 'open',
        'not_applicable' => 'not_applicable',
        'not applicable' => 'not_applicable',
        'notapplicable' => 'not_applicable',
        'not_reviewed' => 'not_reviewed',
        'not reviewed' => 'not_reviewed',
        'notreviewed' => 'not_reviewed',
    ];

    /** @var array<string, string> */
    private const SEVERITIES = [
        'high' => 'high',
        'cat i' => 'high',
        'category 1' => 'high',
        'medium' => 'medium',
        'cat ii' => 'medium',
        'category 2' => 'medium',
        'low' => 'low',
        'cat iii' => 'low',
        'category 3' => 'low',
    ];

    /**
     * @return array{
     *     benchmark: array{title: string, version: string, release: string},
     *     asset: array{hostname: string, ip: ?string, mac: ?string, fqdn: ?string, marking: ?string},
     *     captured_at: CarbonImmutable|null,
     *     checks: list<array{vuln_id: string, rule_id: string, severity: string, status: string, ccis: list<string>, severity_override: ?string, severity_justification: ?string}>,
     *     duplicates: int,
     *     unparsed_statuses: int
     * }
     */
    public function parse(string $xml): array
    {
        $documents = $this->parseAll($xml);

        if (count($documents) > 1) {
            throw new InvalidArgumentException(
                'The checklist contains more than one STIG benchmark; ingest it to get one record per benchmark.'
            );
        }

        return $documents[0];
    }

    /**
     * Parse every distinct benchmark in the checklist. A single-STIG checklist
     * returns one document; a STIG Viewer v3 combined checklist with several
     * different STIGs returns one document per benchmark, while repeated blocks
     * for the same benchmark are merged into one document.
     *
     * @return list<array{
     *     benchmark: array{title: string, version: string, release: string},
     *     asset: array{hostname: string, ip: ?string, mac: ?string, fqdn: ?string, marking: ?string},
     *     captured_at: CarbonImmutable|null,
     *     checks: list<array{vuln_id: string, rule_id: string, severity: string, status: string, ccis: list<string>, severity_override: ?string, severity_justification: ?string}>,
     *     duplicates: int,
     *     unparsed_statuses: int
     * }>
     */
    public function parseAll(string $xml): array
    {
        $document = $this->loader->load($xml);

        if (strtoupper($document->getName()) !== 'CHECKLIST') {
            throw new InvalidArgumentException('The file is not a STIG checklist: the root element is not CHECKLIST.');
        }

        $tree = $this->toArray($document);
        $asset = $this->asset($tree);
        $hostname = $asset['hostname'] ?? $asset['fqdn'];

        if ($hostname === null) {
            throw new InvalidArgumentException('The checklist has no host name, so its evidence cannot be attributed.');
        }

        /** @var array<string, array<string, mixed>> $groups */
        $groups = [];

        foreach ($this->listOf($this->dig($tree, 'STIGS.iSTIG')) as $stig) {
            if (! is_array($stig)) {
                continue;
            }

            $info = $this->stigInfo($stig);
            $title = $this->string($info['title'] ?? null);

            if ($title === null) {
                throw new InvalidArgumentException('The checklist has no STIG title, so its benchmark cannot be identified.');
            }

            $version = $this->string($info['version'] ?? null) ?? '';
            $release = $this->string($info['release'] ?? null) ?? '';
            $key = $title."\0".$version."\0".$release;

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'benchmark' => [
                        'title' => $title,
                        'version' => $version,
                        'release' => $release,
                    ],
                    'captured_at' => $this->capturedAt($info['last-modified'] ?? null),
                    'checks' => [],
                    'seen' => [],
                    'duplicates' => 0,
                    'unparsed' => 0,
                ];
            } elseif ($groups[$key]['captured_at'] === null) {
                $groups[$key]['captured_at'] = $this->capturedAt($info['last-modified'] ?? null);
            }

            foreach ($this->listOf($stig['VULN'] ?? []) as $vulnerability) {
                if (! is_array($vulnerability)) {
                    continue;
                }

                $group = &$groups[$key];
                $data = $this->stigData($vulnerability);

                $vulnId = $this->string($data['values']['vuln_num'] ?? null) ?? '';
                $ruleId = $this->string($data['values']['rule_id'] ?? null) ?? '';
                $checkKey = $ruleId !== '' ? $ruleId : $vulnId;

                if ($checkKey === '') {
                    $group['unparsed']++;

                    continue;
                }

                if (isset($group['seen'][$checkKey])) {
                    $group['duplicates']++;

                    continue;
                }

                $group['seen'][$checkKey] = true;

                $status = $this->status($vulnerability['STATUS'] ?? $data['values']['status'] ?? null);

                if ($status === 'unknown') {
                    $group['unparsed']++;
                }

                $group['checks'][] = [
                    'vuln_id' => $vulnId,
                    'rule_id' => $ruleId,
                    'severity' => $this->severity($data['values']['severity'] ?? null),
                    'status' => $status,
                    'ccis' => $data['ccis'],
                    // An assessor override is a fact to preserve, never a pass: it
                    // does not change the status and cannot close a finding (ADR 0066).
                    'severity_override' => $this->string($vulnerability['SEVERITY_OVERRIDE'] ?? null),
                    'severity_justification' => $this->string($vulnerability['SEVERITY_JUSTIFICATION'] ?? null),
                ];

                unset($group);
            }
        }

        $documents = [];

        foreach ($groups as $group) {
            if ($group['checks'] === []) {
                continue;
            }

            $documents[] = [
                'benchmark' => $group['benchmark'],
                'asset' => [
                    'hostname' => $hostname,
                    'ip' => $asset['ip'],
                    'mac' => $asset['mac'],
                    'fqdn' => $asset['fqdn'],
                    'marking' => $asset['marking'],
                ],
                'captured_at' => $group['captured_at'],
                'checks' => $group['checks'],
                'duplicates' => $group['duplicates'],
                'unparsed_statuses' => $group['unparsed'],
            ];
        }

        if ($documents === []) {
            throw new InvalidArgumentException('The checklist contains no VULN records.');
        }

        return array_values($documents);
    }

    /**
     * Convert the document to arrays once so repeated elements (STIG_DATA,
     * VULN, SI_DATA) keep every occurrence instead of the last one.
     *
     * @return array<string, mixed>|string
     */
    private function toArray(SimpleXMLElement $node): array|string
    {
        $children = $node->children();

        if ($children->count() === 0) {
            return trim((string) $node);
        }

        $result = [];

        foreach ($children as $name => $child) {
            $value = $this->toArray($child);

            if (! array_key_exists($name, $result)) {
                $result[$name] = $value;

                continue;
            }

            if (is_array($result[$name]) && array_is_list($result[$name])) {
                $result[$name][] = $value;

                continue;
            }

            $result[$name] = [$result[$name], $value];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $stig
     * @return array<string, string>
     */
    private function stigInfo(array $stig): array
    {
        $info = [];

        foreach ($this->listOf($this->dig($stig, 'STIG_INFO.SI_DATA')) as $data) {
            if (! is_array($data)) {
                continue;
            }

            $name = $this->string($data['SID_NAME'] ?? null);

            if ($name === null) {
                continue;
            }

            $info[strtolower($name)] ??= $this->string($data['SID_DATA'] ?? null) ?? '';
        }

        return $info;
    }

    /**
     * @param  array<string, mixed>|string  $tree
     * @return array{hostname: ?string, ip: ?string, mac: ?string, fqdn: ?string, marking: ?string}
     */
    private function asset(array|string $tree): array
    {
        $asset = $this->dig($tree, 'ASSET');
        $asset = is_array($asset) ? $asset : [];

        return [
            'hostname' => $this->string($asset['HOST_NAME'] ?? null),
            'ip' => $this->string($asset['HOST_IP'] ?? null),
            'mac' => $this->string($asset['HOST_MAC'] ?? null),
            'fqdn' => $this->string($asset['HOST_FQDN'] ?? null),
            'marking' => $this->string($asset['MARKING'] ?? null),
        ];
    }

    /**
     * STIG_DATA is a list of VULN_ATTRIBUTE/ATTRIBUTE_DATA pairs. CCI_REF is
     * repeated, so it is collected separately; the remaining attributes are
     * single-valued and the first one wins.
     *
     * @param  array<string, mixed>  $vulnerability
     * @return array{values: array<string, string>, ccis: list<string>}
     */
    private function stigData(array $vulnerability): array
    {
        $values = [];
        $ccis = [];

        foreach ($this->listOf($vulnerability['STIG_DATA'] ?? []) as $data) {
            if (! is_array($data)) {
                continue;
            }

            $attribute = $this->string($data['VULN_ATTRIBUTE'] ?? null);
            $value = $this->string($data['ATTRIBUTE_DATA'] ?? null);

            if ($attribute === null || $value === null) {
                continue;
            }

            $key = strtolower($attribute);

            if ($key === 'cci_ref') {
                foreach (preg_split('/[\s,]+/', $value) ?: [] as $cci) {
                    if (preg_match('/^CCI-\d+$/i', $cci) === 1) {
                        $ccis[] = strtoupper($cci);
                    }
                }

                continue;
            }

            $values[$key] ??= $value;
        }

        return ['values' => $values, 'ccis' => array_values(array_unique($ccis))];
    }

    /**
     * Read a dotted path from the converted tree.
     */
    private function dig(array|string $tree, string $path): mixed
    {
        $value = $tree;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * A path can hold one element or a list of them. Return a list either way.
     *
     * @return list<mixed>
     */
    private function listOf(mixed $value): array
    {
        if (! is_array($value)) {
            return $value === null ? [] : [$value];
        }

        return array_is_list($value) ? $value : [$value];
    }

    private function status(mixed $value): string
    {
        $key = strtolower(trim((string) $value));

        return self::STATUSES[$key] ?? 'unknown';
    }

    private function severity(mixed $value): string
    {
        $key = strtolower(trim((string) $value));

        return self::SEVERITIES[$key] ?? 'unknown';
    }

    private function capturedAt(mixed $value): ?CarbonImmutable
    {
        $text = $this->string($value);

        if ($text === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($text)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function string(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
