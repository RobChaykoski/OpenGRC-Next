<?php

namespace App\Console\Commands;

use App\Services\Posture\PostureInventoryIngestor;
use Illuminate\Console\Command;
use Throwable;

/**
 * Turn one posture inventory file into proposed register entries.
 *
 * The client writes the file on the host; this command reads it and upserts
 * Applications (Discovered) and ModelArtifacts (Proposed). It is idempotent.
 */
class IngestPostureInventory extends Command
{
    protected $signature = 'opengrc:posture:ingest
                            {path : Path to an opengrc.posture/v1 JSON file}
                            {--dry-run : Report what would change without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Ingest a posture inventory into applications, AI models and evidence';

    public function handle(PostureInventoryIngestor $ingestor): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path)) {
            $this->error("No inventory file at {$path}.");

            return self::FAILURE;
        }

        try {
            $inventory = json_decode(
                (string) file_get_contents($path),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (Throwable $exception) {
            $this->error('The inventory is not valid JSON: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! is_array($inventory)) {
            $this->error('The inventory must be a JSON object.');

            return self::FAILURE;
        }

        try {
            $report = $ingestor->ingest($inventory, (bool) $this->option('dry-run'));
        } catch (Throwable $exception) {
            $this->error('Ingestion failed: '.$exception->getMessage());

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
                ['Asset', $report['asset']],
                ['Asset created', $report['asset_created'] ? 'yes' : 'no'],
                ['Applications seen', $report['applications_seen']],
                ['Applications created', $report['applications_created']],
                ['Applications updated', $report['applications_updated']],
                ['Models seen', $report['models_seen']],
                ['Models created', $report['models_created']],
                ['Models updated', $report['models_updated']],
                ['Evidence record', $report['evidence_record_id'] ?? '—'],
                ['Dry run', $report['dry_run'] ? 'yes' : 'no'],
            ]
        );

        $this->info($report['dry_run'] ? 'Dry run: nothing was written.' : 'Inventory ingested.');

        return self::SUCCESS;
    }
}
