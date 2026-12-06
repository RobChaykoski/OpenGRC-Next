<?php

namespace App\Console\Commands;

use App\Services\Stig\StigIngestor;
use Illuminate\Console\Command;
use Throwable;

/**
 * Turn one STIG artefact into control evidence.
 *
 * `.ckl` files are parsed as checklists; `.xml`/`.xccdf` files as XCCDF SCAP
 * results. The format can be forced with --format. Rule evaluation is a
 * separate step.
 */
class IngestStigChecklist extends Command
{
    protected $signature = 'opengrc:stig:ingest
                            {path : Path to a .ckl checklist or an XCCDF .xml result}
                            {--format=auto : auto, ckl or xccdf}
                            {--dry-run : Report what would change without writing}
                            {--json : Output machine-readable JSON}
                            {--origin= : How the file was produced: manual or scan}';

    protected $description = 'Ingest a STIG checklist or XCCDF scan into control evidence';

    public function handle(StigIngestor $ingestor): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path)) {
            $this->error("No STIG file at {$path}.");

            return self::FAILURE;
        }

        $format = $this->format($path);

        if ($format === null) {
            $this->error('Cannot tell the format from the extension. Use --format=ckl or --format=xccdf.');

            return self::FAILURE;
        }

        try {
            $report = $format === 'xccdf'
                ? $ingestor->ingestXccdfFile(
                    $path,
                    (bool) $this->option('dry-run'),
                    $this->option('origin') === null ? null : (string) $this->option('origin'),
                )
                : $ingestor->ingestFile(
                    $path,
                    (bool) $this->option('dry-run'),
                    $this->option('origin') === null ? null : (string) $this->option('origin'),
                );
        } catch (Throwable $exception) {
            $this->error('STIG ingest failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_merge(['generated_at' => now()->toIso8601String()], $report),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            return self::SUCCESS;
        }

        $this->table(['Field', 'Value'], $this->rows($report));

        if (($report['benchmark_reviewed'] ?? true) === false) {
            $this->warn(
                'No reviewed benchmark matches this title. The evidence is stored, but rules are scoped '
                .'to a reviewed slug and will not apply until config/stig.php lists the title as a benchmark or alias.'
            );
        }

        if (($report['checks_unlinked'] ?? 0) > 0) {
            $this->warn(
                $report['checks_unlinked'].' check(s) had no reviewed CCI-to-control mapping and were stored unlinked. '
                .'They are counted, not guessed.'
            );
        }

        if (isset($report['coverage']['benchmark_rules']) && $report['coverage']['benchmark_rules'] > 0) {
            $scanned = (int) ($report['coverage']['scanned_rules'] ?? 0);
            $total = (int) $report['coverage']['benchmark_rules'];

            $this->comment("Coverage: {$scanned} of {$total} benchmark rules were evaluated by this scan.");
        }

        $this->info($report['dry_run'] ? 'Dry run: nothing was written.' : 'STIG evidence ingested.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<array{0: string, 1: mixed}>
     */
    private function rows(array $report): array
    {
        $rows = [
            ['Format', $report['format'] ?? 'ckl'],
            ['Benchmark', $report['benchmark']],
        ];

        if (isset($report['targets'])) {
            $rows[] = ['Targets', $report['targets']];
            $rows[] = ['Targets skipped', $report['targets_skipped'] ?? 0];
        } else {
            $rows[] = ['Host', $report['hostname']];
        }

        $rows = array_merge($rows, [
            ['Checks', $report['checks_seen']],
            ['Controls linked', $report['controls_linked']],
            ['Checks unlinked', $report['checks_unlinked']],
            ['Unlinked CCIs', $report['unlinked_cci_count']],
            ['Assets created', $report['assets_created']],
            ['Evidence records created', $report['evidence_records_created']],
            ['Evidence records duplicate', $report['evidence_records_duplicate']],
            ['Dry run', $report['dry_run'] ? 'yes' : 'no'],
        ]);

        return $rows;
    }

    private function format(string $path): ?string
    {
        $option = strtolower(trim((string) $this->option('format')));

        if (in_array($option, ['ckl', 'xccdf'], true)) {
            return $option;
        }

        if ($option !== '' && $option !== 'auto') {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'ckl' => 'ckl',
            'xml', 'xccdf' => 'xccdf',
            default => null,
        };
    }
}
