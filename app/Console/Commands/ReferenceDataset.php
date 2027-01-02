<?php

namespace App\Console\Commands;

use App\Services\ReferenceData\ReferenceDatasetRepository;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'opengrc:reference-dataset')]
class ReferenceDataset extends Command
{
    protected $signature = 'opengrc:reference-dataset
                            {dataset=agent-index : Dataset code from config/reference_datasets.php}
                            {--list : List registered reference datasets}
                            {--validate : Validate file hashes, counts, identifiers and references}
                            {--type= : Search record type: agents or auditors}
                            {--query= : Case-insensitive text search}
                            {--category= : Filter agents by category slug or name}
                            {--framework= : Filter agents/auditors by framework slug or name}
                            {--country= : Filter by HQ country}
                            {--task= : Filter agents by task tag}
                            {--limit=50 : Maximum records to print (0 for all)}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Read-only search and validation for external reference datasets (no database import)';

    public function handle(ReferenceDatasetRepository $repository): int
    {
        try {
            if ($this->option('list')) {
                return $this->listDatasets($repository);
            }

            $code = (string) $this->argument('dataset');
            $definition = $repository->definition($code);
            $type = $this->option('type');

            if ($this->option('validate')) {
                return $this->validateDataset($repository, $code);
            }

            if ($type === null || $type === '') {
                return $this->showSummary($repository, $code, $definition);
            }

            $type = strtolower((string) $type);

            if (! in_array($type, ['agents', 'auditors'], true)) {
                $this->error('The --type option must be agents or auditors.');

                return self::FAILURE;
            }

            if ($type === 'auditors' && ($this->option('category') || $this->option('task'))) {
                $this->error('--category and --task filters apply only to agents.');

                return self::FAILURE;
            }

            $limitRaw = (string) $this->option('limit');

            if (! ctype_digit($limitRaw)) {
                $this->error('The --limit option must be a non-negative integer.');

                return self::FAILURE;
            }

            return $this->search($repository, $code, $type, (int) $limitRaw);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    protected function listDatasets(ReferenceDatasetRepository $repository): int
    {
        $datasets = $repository->datasets();

        if ($this->option('json')) {
            $rows = [];
            foreach ($datasets as $code => $definition) {
                $rows[] = [
                    'code' => $code,
                    'name' => $definition['name'] ?? $code,
                    'publisher' => $definition['publisher'] ?? null,
                    'version' => $definition['version'] ?? null,
                    'generated' => $definition['generated'] ?? null,
                    'licence' => $definition['licence'] ?? null,
                    'provenance' => $definition['provenance'] ?? null,
                    'expected' => $definition['expected'] ?? [],
                    'note' => $definition['note'] ?? null,
                ];
            }

            return $this->writeJson($rows);
        }

        $rows = [];
        foreach ($datasets as $code => $definition) {
            $expected = is_array($definition['expected'] ?? null) ? $definition['expected'] : [];
            $rows[] = [
                $code,
                $definition['name'] ?? $code,
                $definition['version'] ?? '-',
                $definition['licence'] ?? '-',
                $expected['agents'] ?? '-',
                $expected['auditors'] ?? '-',
                $definition['publisher'] ?? '-',
            ];
        }

        $this->table(['Code', 'Dataset', 'Version', 'Licence', 'Agents', 'Auditors', 'Publisher'], $rows);
        $this->line('Reference datasets are read-only files; nothing is loaded into the OpenGRC database.');
        $this->line('Validate with: php artisan opengrc:reference-dataset <code> --validate');
        $this->line('Search with:   php artisan opengrc:reference-dataset <code> --type=agents|auditors [filters]');

        return self::SUCCESS;
    }

    protected function validateDataset(ReferenceDatasetRepository $repository, string $code): int
    {
        $result = $repository->validate($code);

        if ($this->option('json')) {
            $exitCode = $this->writeJson($result);
            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }

            return $result['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $rows = [];
        foreach ($result['checks'] as $check) {
            $rows[] = [$check['name'], $check['passed'] ? 'PASS' : 'FAIL', $check['detail']];
        }

        $this->table(['Check', 'Result', 'Detail'], $rows);

        $failed = count(array_filter($result['checks'], static fn (array $check): bool => ! $check['passed']));

        if ($result['ok']) {
            $this->info(sprintf('%d check(s) passed for reference dataset [%s].', count($result['checks']), $code));
        } else {
            $this->error(sprintf('%d of %d check(s) failed for reference dataset [%s].', $failed, count($result['checks']), $code));
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    protected function showSummary(ReferenceDatasetRepository $repository, string $code, array $definition): int
    {
        $summary = $repository->summary($code);

        if ($this->option('json')) {
            return $this->writeJson($summary);
        }

        $this->info((string) $summary['name']);
        $this->table(
            ['Field', 'Value'],
            [
                ['Code', $code],
                ['Publisher', $summary['publisher'] ?? '-'],
                ['Version', $summary['version'] ?? '-'],
                ['Generated', $summary['generated'] ?? '-'],
                ['Retrieved', $summary['retrieved'] ?? '-'],
                ['Licence', $summary['licence'] ?? '-'],
                ['Provenance', $summary['provenance'] ?? '-'],
                ['Source URL', $summary['source_url'] ?? '-'],
                ['Citation', $summary['citation'] ?? '-'],
                ['Agents', $summary['agents']['count'] ?? 0],
                ['Auditors', $summary['auditors']['count'] ?? 0],
                ['Categories', implode(', ', is_array($summary['categories'] ?? null) ? $summary['categories'] : [])],
                ['Frameworks', implode(', ', is_array($summary['frameworks'] ?? null) ? $summary['frameworks'] : [])],
                ['Regions', implode(', ', is_array($summary['regions'] ?? null) ? $summary['regions'] : [])],
                ['Note', $summary['note'] ?? ''],
            ]
        );

        $this->line('Reference data only: no records are loaded into the OpenGRC database.');
        $this->line('Search with --type=agents|auditors plus optional --query, --category, --framework, --country, --task, --limit=0 and --json.');
        $this->line('Validate with --validate.');

        return self::SUCCESS;
    }

    protected function search(ReferenceDatasetRepository $repository, string $code, string $type, int $limit): int
    {
        $filters = [
            'query' => $this->option('query') !== null ? (string) $this->option('query') : null,
            'category' => $this->option('category') !== null ? (string) $this->option('category') : null,
            'framework' => $this->option('framework') !== null ? (string) $this->option('framework') : null,
            'country' => $this->option('country') !== null ? (string) $this->option('country') : null,
            'task' => $this->option('task') !== null ? (string) $this->option('task') : null,
        ];

        $result = $type === 'agents'
            ? $repository->searchAgents($code, $filters, $limit)
            : $repository->searchAuditors($code, $filters, $limit);

        if ($this->option('json')) {
            $exitCode = $this->writeJson([
                'dataset' => $code,
                'type' => $type,
                'total' => $result['total'],
                'returned' => $result['returned'],
                'filters' => $result['filters'],
                'records' => $result['records'],
            ]);

            return $exitCode;
        }

        if ($type === 'agents') {
            $rows = [];
            foreach ($result['records'] as $record) {
                $rows[] = [
                    $record['slug'] ?? '',
                    $record['name'] ?? '',
                    $record['vendor'] ?? '',
                    $record['hq_country'] ?? '',
                    $record['category'] ?? '',
                    $this->shortList($record['frameworks'] ?? []),
                    $record['last_checked'] ?? '',
                ];
            }

            $this->table(['Slug', 'Name', 'Vendor', 'HQ', 'Category', 'Frameworks', 'Last checked'], $rows);
        } else {
            $rows = [];
            foreach ($result['records'] as $record) {
                $rows[] = [
                    $record['slug'] ?? '',
                    $record['name'] ?? '',
                    $record['hq_country'] ?? '',
                    $this->shortList($record['frameworks'] ?? []),
                    is_array($record['offices'] ?? null) ? count($record['offices']) : 0,
                    is_array($record['accreditations'] ?? null) ? count($record['accreditations']) : 0,
                    $record['last_checked'] ?? '',
                ];
            }

            $this->table(['Slug', 'Name', 'HQ', 'Frameworks', 'Offices', 'Accreditations', 'Last checked'], $rows);
        }

        $this->line(sprintf(
            'Showing %d of %d matching %s record(s) in [%s]. Reference data only; no database import.',
            $result['returned'],
            $result['total'],
            $type,
            $code
        ));

        if ($result['total'] > $result['returned'] && $limit > 0) {
            $this->line('Use --limit=0 or --json to export all matches.');
        }

        return self::SUCCESS;
    }

    protected function shortList(mixed $values, int $maximum = 4): string
    {
        if (! is_array($values)) {
            return (string) $values;
        }

        $strings = array_values(array_map('strval', array_filter($values, static fn (mixed $value): bool => is_scalar($value))));
        if (count($strings) <= $maximum) {
            return implode(', ', $strings);
        }

        return implode(', ', array_slice($strings, 0, $maximum)).' +'.(count($strings) - $maximum);
    }

    protected function writeJson(mixed $payload): int
    {
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false) {
            $this->error('Could not encode output as JSON.');

            return self::FAILURE;
        }

        $this->line($encoded);

        return self::SUCCESS;
    }
}
