<?php

namespace App\Console\Commands;

use App\Services\Patch\NessusIngestor;
use Illuminate\Console\Command;
use Throwable;

/**
 * Turn one Nessus patch scan into per-host evidence.
 */
class IngestNessusScan extends Command
{
    protected $signature = 'opengrc:nessus:ingest
                            {path : Path to a .nessus export}
                            {--dry-run : Report what would change without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Ingest a Nessus patch scan into per-host evidence';

    public function handle(NessusIngestor $ingestor): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path)) {
            $this->error("No Nessus scan at {$path}.");

            return self::FAILURE;
        }

        try {
            $report = $ingestor->ingestFile($path, (bool) $this->option('dry-run'));
        } catch (Throwable $exception) {
            $this->error('Nessus ingest failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_merge(['generated_at' => now()->toIso8601String()], $report),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            return self::SUCCESS;
        }

        $this->table(
            ['Field', 'Value'],
            [
                ['Report', $report['report']],
                ['Hosts', $report['hosts']],
                ['Items', $report['items']],
                ['Critical', $report['counts']['critical']],
                ['High', $report['counts']['high']],
                ['Medium', $report['counts']['medium']],
                ['Low', $report['counts']['low']],
                ['Info', $report['counts']['info']],
                ['Assets created', $report['assets_created']],
                ['Evidence records created', $report['evidence_records_created']],
                ['Evidence records duplicate', $report['evidence_records_duplicate']],
                ['Dry run', $report['dry_run'] ? 'yes' : 'no'],
            ]
        );

        $critical = (int) $report['counts']['critical'];
        $high = (int) $report['counts']['high'];

        if ($critical + $high > 0) {
            $this->warn(
                ($critical + $high).' finding(s) at critical or high severity. '
                .'Import the patch rules to open findings on the mapped control.'
            );
        }

        $this->info($report['dry_run'] ? 'Dry run: nothing was written.' : 'Nessus scan ingested.');

        return self::SUCCESS;
    }
}
