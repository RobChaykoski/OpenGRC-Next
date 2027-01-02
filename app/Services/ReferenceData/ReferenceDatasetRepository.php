<?php

namespace App\Services\ReferenceData;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Read-only access to pinned external reference datasets.
 *
 * Files are shipped verbatim under resources/data/reference and registered in
 * config/reference_datasets.php. Nothing here writes to the database: search
 * output is for research and vendor discovery, not a production import.
 */
class ReferenceDatasetRepository
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public function datasets(): array
    {
        $datasets = config('reference_datasets.datasets', []);

        return is_array($datasets) ? $datasets : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(string $code): array
    {
        $datasets = $this->datasets();

        if (! isset($datasets[$code]) || ! is_array($datasets[$code])) {
            throw new InvalidArgumentException(
                "Unknown reference dataset [{$code}]. Run opengrc:reference-dataset --list to see registered datasets."
            );
        }

        return $datasets[$code];
    }

    /**
     * @return array<string, mixed>
     */
    public function load(string $code, string $fileKey): array
    {
        $definition = $this->definition($code);
        $files = $definition['files'] ?? [];

        if (! is_array($files) || ! isset($files[$fileKey]) || ! is_string($files[$fileKey])) {
            throw new RuntimeException("Reference dataset [{$code}] has no [{$fileKey}] file configured.");
        }

        $relative = $files[$fileKey];
        $path = base_path($relative);

        if (! is_file($path)) {
            throw new RuntimeException("Reference dataset file is missing: {$relative}");
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Cannot read reference dataset file: {$relative}");
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(
                "Reference dataset file is not valid JSON: {$relative}: ".$e->getMessage(),
                0,
                $e
            );
        }

        if (! is_array($decoded)) {
            throw new RuntimeException("Reference dataset file must contain a JSON object: {$relative}");
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    public function agents(string $code): array
    {
        return $this->load($code, 'agents');
    }

    /**
     * @return array<string, mixed>
     */
    public function auditors(string $code): array
    {
        return $this->load($code, 'auditors');
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(string $code): array
    {
        $definition = $this->definition($code);
        $agents = $this->agents($code);
        $auditors = $this->auditors($code);

        return [
            'code' => $code,
            'name' => $definition['name'] ?? $code,
            'publisher' => $definition['publisher'] ?? null,
            'version' => $definition['version'] ?? null,
            'generated' => $definition['generated'] ?? null,
            'retrieved' => $definition['retrieved'] ?? null,
            'licence' => $definition['licence'] ?? null,
            'provenance' => $definition['provenance'] ?? null,
            'source_url' => $definition['source_url'] ?? null,
            'citation' => $definition['citation'] ?? null,
            'note' => $definition['note'] ?? null,
            'agents' => [
                'count' => is_array($agents['agents'] ?? null) ? count($agents['agents']) : 0,
                'meta' => $agents['meta'] ?? [],
            ],
            'auditors' => [
                'count' => is_array($auditors['firms'] ?? null) ? count($auditors['firms']) : 0,
                'meta' => $auditors['meta'] ?? [],
            ],
            'categories' => is_array($agents['categories'] ?? null)
                ? array_map(fn (mixed $category): string => is_array($category) ? (string) ($category['name'] ?? $category['slug'] ?? '') : '', $agents['categories'])
                : [],
            'frameworks' => is_array($agents['frameworks'] ?? null)
                ? array_map(fn (mixed $framework): string => is_array($framework) ? (string) ($framework['name'] ?? $framework['slug'] ?? '') : '', $agents['frameworks'])
                : [],
            'regions' => is_array($agents['regions'] ?? null)
                ? array_map(fn (mixed $region): string => is_array($region) ? (string) ($region['name'] ?? $region['slug'] ?? '') : '', $agents['regions'])
                : [],
        ];
    }

    /**
     * Validate the pinned files, counts, identifiers and references.
     *
     * @return array{ok: bool, checks: array<int, array{name: string, passed: bool, detail: string}>}
     */
    public function validate(string $code): array
    {
        $definition = $this->definition($code);
        $checks = [];
        $addCheck = static function (string $name, bool $passed, string $detail = '') use (&$checks): void {
            $checks[] = ['name' => $name, 'passed' => $passed, 'detail' => $detail];
        };

        $files = is_array($definition['files'] ?? null) ? $definition['files'] : [];
        $hashes = is_array($definition['sha256'] ?? null) ? $definition['sha256'] : [];

        foreach ($files as $key => $relative) {
            if (! is_string($relative)) {
                $addCheck("file:{$key}", false, 'configured path is not a string');

                continue;
            }

            $path = base_path($relative);
            $exists = is_file($path);
            $addCheck("file:{$key}", $exists, $relative);

            if (! $exists) {
                continue;
            }

            if (isset($hashes[$key]) && is_string($hashes[$key])) {
                $actual = hash_file('sha256', $path);
                $passed = $actual === $hashes[$key];
                $addCheck(
                    "sha256:{$key}",
                    $passed,
                    $passed ? substr($actual, 0, 16).'...' : 'expected '.substr($hashes[$key], 0, 16).'..., got '.substr((string) $actual, 0, 16).'...'
                );
            }
        }

        $agents = null;
        $auditors = null;

        try {
            $agents = $this->load($code, 'agents');
            $addCheck('json:agents', true, 'parsed');
        } catch (RuntimeException $e) {
            $addCheck('json:agents', false, $e->getMessage());
        }

        try {
            $auditors = $this->load($code, 'auditors');
            $addCheck('json:auditors', true, 'parsed');
        } catch (RuntimeException $e) {
            $addCheck('json:auditors', false, $e->getMessage());
        }

        $expected = is_array($definition['expected'] ?? null) ? $definition['expected'] : [];

        if ($agents !== null) {
            $records = is_array($agents['agents'] ?? null) ? $agents['agents'] : [];
            $categories = is_array($agents['categories'] ?? null) ? $agents['categories'] : [];
            $frameworks = is_array($agents['frameworks'] ?? null) ? $agents['frameworks'] : [];
            $regions = is_array($agents['regions'] ?? null) ? $agents['regions'] : [];

            $this->checkCount($addCheck, 'count:agents', count($records), $expected['agents'] ?? null);
            $this->checkCount($addCheck, 'count:categories', count($categories), $expected['categories'] ?? null);
            $this->checkCount($addCheck, 'count:frameworks', count($frameworks), $expected['frameworks'] ?? null);
            $this->checkCount($addCheck, 'count:regions', count($regions), $expected['regions'] ?? null);
            $this->checkUniqueSlugs($addCheck, 'unique:agent-slugs', $records);
            $this->checkRequiredFields($addCheck, 'required:agent-fields', $records, ['slug', 'name', 'vendor', 'url', 'summary', 'last_checked']);
            $this->checkAgentReferences($addCheck, $records, $categories, $frameworks, $regions);

            $license = is_array($agents['meta'] ?? null) ? (string) ($agents['meta']['license'] ?? '') : '';
            $addCheck(
                'licence:agents-meta',
                $this->normalise($license) === $this->normalise((string) ($definition['licence'] ?? '')),
                $license !== '' ? "meta.license={$license}" : 'meta.license is missing'
            );
        }

        if ($auditors !== null) {
            $records = is_array($auditors['firms'] ?? null) ? $auditors['firms'] : [];

            $this->checkCount($addCheck, 'count:auditors', count($records), $expected['auditors'] ?? null);
            $this->checkUniqueSlugs($addCheck, 'unique:auditor-slugs', $records);
            $this->checkRequiredFields($addCheck, 'required:auditor-fields', $records, ['slug', 'name', 'website', 'hq_country', 'summary', 'last_checked']);

            $license = is_array($auditors['meta'] ?? null) ? (string) ($auditors['meta']['license'] ?? '') : '';
            $addCheck(
                'licence:auditors-meta',
                $this->normalise($license) === $this->normalise((string) ($definition['licence'] ?? '')),
                $license !== '' ? "meta.license={$license}" : 'meta.license is missing'
            );
        }

        $noticeKey = 'notice';
        if (isset($files[$noticeKey]) && is_string($files[$noticeKey])) {
            $noticePath = base_path($files[$noticeKey]);
            $notice = is_file($noticePath) ? (string) file_get_contents($noticePath) : '';
            $addCheck(
                'notice:attribution',
                str_contains($notice, 'CC BY 4.0') && str_contains($notice, 'theagentindex.io'),
                'NOTICE records CC BY 4.0 attribution and source'
            );
        }

        $ok = true;
        foreach ($checks as $check) {
            if (! $check['passed']) {
                $ok = false;

                break;
            }
        }

        return ['ok' => $ok, 'checks' => $checks];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return array{total: int, returned: int, records: array<int, array<string, mixed>>, filters: array<string, string>}
     */
    public function searchAgents(string $code, array $filters = [], int $limit = 50): array
    {
        $document = $this->agents($code);
        $records = is_array($document['agents'] ?? null) ? $document['agents'] : [];
        $categories = [];
        if (is_array($document['categories'] ?? null)) {
            foreach ($document['categories'] as $category) {
                if (is_array($category) && isset($category['slug'])) {
                    $categories[(string) $category['slug']] = (string) ($category['name'] ?? '');
                }
            }
        }

        $cleanFilters = $this->cleanFilters($filters);
        $matched = [];

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            if (! $this->matchesAgents($record, $cleanFilters, $categories)) {
                continue;
            }

            $matched[] = $record;
        }

        $total = count($matched);
        if ($limit > 0) {
            $matched = array_slice($matched, 0, $limit);
        }

        return [
            'total' => $total,
            'returned' => count($matched),
            'records' => $matched,
            'filters' => $cleanFilters,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return array{total: int, returned: int, records: array<int, array<string, mixed>>, filters: array<string, string>}
     */
    public function searchAuditors(string $code, array $filters = [], int $limit = 50): array
    {
        $document = $this->auditors($code);
        $records = is_array($document['firms'] ?? null) ? $document['firms'] : [];
        $cleanFilters = $this->cleanFilters($filters);
        $matched = [];

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            if (! $this->matchesAuditors($record, $cleanFilters)) {
                continue;
            }

            $matched[] = $record;
        }

        $total = count($matched);
        if ($limit > 0) {
            $matched = array_slice($matched, 0, $limit);
        }

        return [
            'total' => $total,
            'returned' => count($matched),
            'records' => $matched,
            'filters' => $cleanFilters,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @param  array<string, string>  $categories
     */
    private function matchesAgents(array $record, array $filters, array $categories): bool
    {
        if (isset($filters['query']) && $filters['query'] !== '') {
            $haystack = $this->flattenText([
                $record['slug'] ?? '',
                $record['name'] ?? '',
                $record['vendor'] ?? '',
                $record['hq_country'] ?? '',
                $record['hq_region'] ?? '',
                $record['category'] ?? '',
                $record['categories'] ?? [],
                $record['summary'] ?? '',
                $record['description'] ?? '',
                $record['pricing'] ?? '',
                $record['pricing_model'] ?? '',
                $record['frameworks'] ?? [],
                $record['frameworks_claimed'] ?? [],
                $record['tasks'] ?? [],
                $record['integrations'] ?? [],
                $record['url'] ?? '',
                $record['last_checked'] ?? '',
            ]);

            if (mb_stripos($haystack, $filters['query']) === false) {
                return false;
            }
        }

        if (isset($filters['category']) && $filters['category'] !== '') {
            $wanted = strtolower($filters['category']);
            $recordCategories = is_array($record['categories'] ?? null) ? $record['categories'] : [];
            if (isset($record['category'])) {
                $recordCategories[] = $record['category'];
            }

            $matches = false;
            foreach ($recordCategories as $category) {
                $slug = strtolower((string) $category);
                $name = strtolower($categories[(string) $category] ?? '');
                if ($slug === $wanted || ($name !== '' && $name === $wanted)) {
                    $matches = true;

                    break;
                }
            }

            if (! $matches) {
                return false;
            }
        }

        if (isset($filters['framework']) && $filters['framework'] !== '') {
            $wanted = $this->normalise($filters['framework']);
            $recordFrameworks = array_merge(
                is_array($record['frameworks'] ?? null) ? $record['frameworks'] : [],
                is_array($record['frameworks_claimed'] ?? null) ? $record['frameworks_claimed'] : []
            );

            $matches = false;
            foreach ($recordFrameworks as $framework) {
                if ($this->normalise((string) $framework) === $wanted) {
                    $matches = true;

                    break;
                }
            }

            if (! $matches) {
                return false;
            }
        }

        if (isset($filters['task']) && $filters['task'] !== '') {
            $wanted = strtolower($filters['task']);
            $tasks = is_array($record['tasks'] ?? null) ? $record['tasks'] : [];
            if (! in_array($wanted, array_map('strtolower', array_map('strval', $tasks)), true)) {
                return false;
            }
        }

        return ! isset($filters['country']) || $filters['country'] === ''
            || $this->countryMatches((string) ($record['hq_country'] ?? ''), $filters['country']);
    }

    /**
     * @param  array<string, string|null>  $filters
     */
    private function matchesAuditors(array $record, array $filters): bool
    {
        if (isset($filters['query']) && $filters['query'] !== '') {
            $haystack = $this->flattenText([
                $record['slug'] ?? '',
                $record['name'] ?? '',
                $record['website'] ?? '',
                $record['hq_country'] ?? '',
                $record['summary'] ?? '',
                $record['frameworks'] ?? [],
                $record['accreditations'] ?? [],
                $record['offices'] ?? [],
                $record['partner_tools'] ?? [],
                $record['government_body'] ?? false,
                $record['last_checked'] ?? '',
            ]);

            if (mb_stripos($haystack, $filters['query']) === false) {
                return false;
            }
        }

        if (isset($filters['framework']) && $filters['framework'] !== '') {
            $wanted = $this->normalise($filters['framework']);
            $frameworks = is_array($record['frameworks'] ?? null) ? $record['frameworks'] : [];
            $matches = false;

            foreach ($frameworks as $framework) {
                if ($this->normalise((string) $framework) === $wanted) {
                    $matches = true;

                    break;
                }
            }

            if (! $matches) {
                return false;
            }
        }

        return ! isset($filters['country']) || $filters['country'] === ''
            || $this->countryMatches((string) ($record['hq_country'] ?? ''), $filters['country']);
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return array<string, string>
     */
    private function cleanFilters(array $filters): array
    {
        $clean = [];

        foreach (['query', 'category', 'framework', 'country', 'task'] as $key) {
            if (isset($filters[$key]) && is_string($filters[$key]) && trim($filters[$key]) !== '') {
                $clean[$key] = trim($filters[$key]);
            }
        }

        return $clean;
    }

    private function countryMatches(string $recordCountry, string $wanted): bool
    {
        $aliases = [
            'us' => 'unitedstates',
            'usa' => 'unitedstates',
            'unitedstatesofamerica' => 'unitedstates',
            'uk' => 'unitedkingdom',
            'greatbritain' => 'unitedkingdom',
            'uae' => 'unitedarabemirates',
        ];

        $record = $this->normalise($recordCountry);
        $filter = $this->normalise($wanted);
        $record = $aliases[$record] ?? $record;
        $filter = $aliases[$filter] ?? $filter;

        return $filter !== '' && str_contains($record, $filter);
    }

    private function normalise(string $value): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $value));
    }

    private function flattenText(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = $this->flattenText($item);
            }

            return implode(' ', $parts);
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param  callable(string, bool, string=): void  $addCheck
     */
    private function checkCount(callable $addCheck, string $name, int $actual, mixed $expected): void
    {
        if (! is_int($expected)) {
            $addCheck($name, false, 'expected count is not configured');

            return;
        }

        $addCheck($name, $actual === $expected, "expected {$expected}, got {$actual}");
    }

    /**
     * @param  callable(string, bool, string=): void  $addCheck
     * @param  array<int, mixed>  $records
     */
    private function checkUniqueSlugs(callable $addCheck, string $name, array $records): void
    {
        $slugs = [];
        foreach ($records as $record) {
            if (is_array($record) && isset($record['slug'])) {
                $slugs[] = (string) $record['slug'];
            }
        }

        $duplicates = array_keys(array_filter(array_count_values($slugs), static fn (int $count): bool => $count > 1));
        $addCheck(
            $name,
            $duplicates === [] && count($slugs) === count($records),
            $duplicates === [] ? count($slugs).' unique slug(s)' : 'duplicate: '.implode(', ', array_slice($duplicates, 0, 5))
        );
    }

    /**
     * @param  callable(string, bool, string=): void  $addCheck
     * @param  array<int, mixed>  $records
     * @param  array<int, string>  $fields
     */
    private function checkRequiredFields(callable $addCheck, string $name, array $records, array $fields): void
    {
        $missing = 0;

        foreach ($records as $record) {
            if (! is_array($record)) {
                $missing++;

                continue;
            }

            foreach ($fields as $field) {
                if (! isset($record[$field]) || trim((string) $record[$field]) === '') {
                    $missing++;

                    break;
                }
            }
        }

        $addCheck($name, $missing === 0, $missing === 0 ? count($records).' record(s) complete' : "{$missing} record(s) missing required fields");
    }

    /**
     * @param  callable(string, bool, string=): void  $addCheck
     * @param  array<int, mixed>  $records
     * @param  array<int, mixed>  $categories
     * @param  array<int, mixed>  $frameworks
     * @param  array<int, mixed>  $regions
     */
    private function checkAgentReferences(callable $addCheck, array $records, array $categories, array $frameworks, array $regions): void
    {
        $categorySlugs = [];
        foreach ($categories as $category) {
            if (is_array($category) && isset($category['slug'])) {
                $categorySlugs[] = (string) $category['slug'];
            }
        }

        $frameworkSlugs = [];
        foreach ($frameworks as $framework) {
            if (is_array($framework) && isset($framework['slug'])) {
                $frameworkSlugs[] = (string) $framework['slug'];
            }
        }

        $regionSlugs = [];
        foreach ($regions as $region) {
            if (is_array($region) && isset($region['slug'])) {
                $regionSlugs[] = (string) $region['slug'];
            }
        }

        $invalid = 0;

        foreach ($records as $record) {
            if (! is_array($record)) {
                $invalid++;

                continue;
            }

            if (! in_array((string) ($record['category'] ?? ''), $categorySlugs, true)) {
                $invalid++;

                continue;
            }

            if (! in_array((string) ($record['hq_region'] ?? ''), $regionSlugs, true)) {
                $invalid++;

                continue;
            }

            foreach ((is_array($record['frameworks'] ?? null) ? $record['frameworks'] : []) as $framework) {
                if (! in_array((string) $framework, $frameworkSlugs, true)) {
                    $invalid++;

                    break;
                }
            }
        }

        $addCheck(
            'references:agent-category-region-framework',
            $invalid === 0,
            $invalid === 0 ? count($records).' record(s) reference configured values' : "{$invalid} record(s) contain unknown references"
        );
    }
}
