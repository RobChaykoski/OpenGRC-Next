<?php

namespace App\Services\Stig;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;

/**
 * Parse one XCCDF SCAP result (DISA SCC, Nessus, OpenSCAP, Evaluate-STIG).
 *
 * A scan is a subset: the benchmark defines every rule, the TestResult carries
 * only the rules the scanner evaluated. The parser therefore returns both
 * counts so the ingest can record coverage, and a rule the scan never touched
 * is simply absent, which stays Unknown when a control is evaluated.
 *
 * Result mapping:
 *
 *   pass           -> not_a_finding
 *   fixed          -> not_a_finding  (remediated during the scan)
 *   fail           -> open
 *   notapplicable  -> not_applicable
 *   notchecked     -> not_reviewed
 *   unknown, error, informational -> unknown
 */
final class XccdfParser
{
    /** @var array<string, string> */
    private const RESULTS = [
        'pass' => 'not_a_finding',
        'fixed' => 'not_a_finding',
        'fail' => 'open',
        'notapplicable' => 'not_applicable',
        'notchecked' => 'not_reviewed',
        'unknown' => 'unknown',
        'error' => 'unknown',
        'informational' => 'unknown',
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

    public function __construct(protected XmlLoader $loader) {}

    /**
     * @return array{
     *     benchmark: array{title: string, version: string, release: string, rules: int, reviewed: bool},
     *     targets: list<array{
     *         target: string,
     *         captured_at: CarbonImmutable|null,
     *         checks: list<array{vuln_id: string, rule_id: string, severity: string, status: string, ccis: list<string>, severity_override: null, severity_justification: null}>,
     *         scanned: int,
     *         duplicates: int,
     *         unparsed_statuses: int
     *     }>,
     *     skipped_targets: int
     * }
     */
    public function parse(string $xml): array
    {
        $document = $this->loader->load($xml, 'XCCDF result');

        $root = strtolower($document->getName());

        if ($root === 'testresult') {
            throw new InvalidArgumentException(
                'The XCCDF file is a bare TestResult. Export the benchmark with its results so the rules, severities and CCI references are available.'
            );
        }

        if ($root !== 'benchmark') {
            throw new InvalidArgumentException('The file is not an XCCDF result: the root element is not Benchmark.');
        }

        $namespace = $document->getNamespaces()[''] ?? null;
        $prefix = '';

        if (is_string($namespace) && $namespace !== '') {
            $document->registerXPathNamespace('x', $namespace);
            $prefix = 'x:';
        }

        $title = $this->text($this->first($document, '//'.$prefix.'Benchmark/'.$prefix.'title'));

        if ($title === null) {
            throw new InvalidArgumentException('The XCCDF benchmark has no title, so its benchmark cannot be identified.');
        }

        $definitions = [];

        foreach ($this->all($document, '//'.$prefix.'Benchmark//'.$prefix.'Rule') as $rule) {
            $id = $this->text($rule['id'] ?? null);

            if ($id === null) {
                continue;
            }

            $definitions[$id] = [
                'severity' => $this->severity($rule['severity'] ?? null),
                'ccis' => $this->ccis($rule, $prefix),
                'vuln_id' => $this->vulnId($rule, $prefix),
            ];
        }

        $targets = [];
        $skipped = 0;

        foreach ($this->all($document, '//'.$prefix.'TestResult') as $result) {
            $target = $this->target($result, $prefix);

            if ($target === null) {
                $skipped++;

                continue;
            }

            $checks = [];
            $seen = [];
            $duplicates = 0;
            $unparsed = 0;

            foreach ($this->all($result, $prefix.'rule-result') as $ruleResult) {
                $idref = $this->text($ruleResult['idref'] ?? null);

                if ($idref === null) {
                    continue;
                }

                if (isset($seen[$idref])) {
                    $duplicates++;

                    continue;
                }

                $seen[$idref] = true;

                $definition = $definitions[$idref] ?? ['severity' => 'unknown', 'ccis' => [], 'vuln_id' => ''];

                $status = $this->status($this->text($this->first($ruleResult, $prefix.'result')));

                if ($status === 'unknown') {
                    $unparsed++;
                }

                $checks[] = [
                    'vuln_id' => $definition['vuln_id'],
                    'rule_id' => $idref,
                    'severity' => $definition['severity'] !== 'unknown'
                        ? $definition['severity']
                        : $this->severity($ruleResult['severity'] ?? null),
                    'status' => $status,
                    'ccis' => $definition['ccis'] !== [] ? $definition['ccis'] : $this->ccis($ruleResult, $prefix),
                    // XCCDF has no assessor override fields.
                    'severity_override' => null,
                    'severity_justification' => null,
                ];
            }

            if ($checks === []) {
                $skipped++;

                continue;
            }

            $targets[] = [
                'target' => $target,
                'captured_at' => $this->capturedAt(
                    $this->text($result['end-time'] ?? null) ?? $this->text($result['start-time'] ?? null)
                ),
                'checks' => $checks,
                'scanned' => count($checks),
                'duplicates' => $duplicates,
                'unparsed_statuses' => $unparsed,
            ];
        }

        if ($targets === []) {
            throw new InvalidArgumentException('The XCCDF file has no test result with a target and at least one rule result.');
        }

        return [
            'benchmark' => [
                'title' => $title,
                'version' => $this->text($this->first($document, '//'.$prefix.'Benchmark/'.$prefix.'version')) ?? '',
                'release' => '',
                'rules' => count($definitions),
                'reviewed' => false,
            ],
            'targets' => $targets,
            'skipped_targets' => $skipped,
        ];
    }

    private function target(SimpleXMLElement $result, string $prefix): ?string
    {
        $target = $this->text($this->first($result, $prefix.'target'));

        if ($target === null) {
            return null;
        }

        // A service scan can report host:port. Keep the host identity only.
        if (preg_match('/^([^:]+):\d+$/', $target, $matches) === 1) {
            $target = $matches[1];
        }

        return $target;
    }

    /**
     * @return list<string>
     */
    private function ccis(SimpleXMLElement $node, string $prefix): array
    {
        $ccis = [];

        foreach ($this->all($node, $prefix.'ident') as $ident) {
            $system = strtolower((string) ($ident['system'] ?? ''));
            $value = $this->text((string) $ident);

            if ($value === null || ! str_contains($system, 'cci')) {
                continue;
            }

            if (preg_match('/^CCI-\d+$/i', $value) === 1) {
                $ccis[] = strtoupper($value);
            }
        }

        return array_values(array_unique($ccis));
    }

    private function vulnId(SimpleXMLElement $node, string $prefix): string
    {
        foreach ($this->all($node, $prefix.'ident') as $ident) {
            $system = strtolower((string) ($ident['system'] ?? ''));
            $value = $this->text((string) $ident);

            if ($value === null || ! str_contains($system, 'stig')) {
                continue;
            }

            if (preg_match('/^V-\d+$/i', $value) === 1) {
                return strtoupper($value);
            }
        }

        return '';
    }

    /**
     * @return list<SimpleXMLElement>
     */
    private function all(SimpleXMLElement $node, string $path): array
    {
        $namespace = $node->getDocNamespaces()[''] ?? null;

        if (is_string($namespace) && $namespace !== '') {
            // Register on the queried node as well as the root: the prefix
            // table is per XPath context, not per document.
            $node->registerXPathNamespace('x', $namespace);
        }

        $result = $node->xpath($path);

        return is_array($result) ? $result : [];
    }

    private function first(SimpleXMLElement $node, string $path): ?SimpleXMLElement
    {
        return $this->all($node, $path)[0] ?? null;
    }

    private function status(?string $value): string
    {
        return self::RESULTS[strtolower(trim((string) $value))] ?? 'unknown';
    }

    private function severity(mixed $value): string
    {
        return self::SEVERITIES[strtolower(trim((string) $value))] ?? 'unknown';
    }

    private function capturedAt(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function text(mixed $value): ?string
    {
        if ($value instanceof SimpleXMLElement) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
