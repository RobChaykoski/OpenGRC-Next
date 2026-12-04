<?php

namespace App\Console\Commands;

use App\Services\Network\NetworkPostureIngestor;
use Illuminate\Console\Command;
use Throwable;

/**
 * Turn one network posture document into per-device evidence.
 *
 * The collector runs on the management host and writes the document; this
 * command reads it, resolves or proposes the assets, and stores one append-only
 * evidence record per device. Rule evaluation is a separate step.
 */
class IngestNetworkPosture extends Command
{
    protected $signature = 'opengrc:network:ingest
                            {path : Path to an opengrc.network-posture/v1 JSON file}
                            {--dry-run : Report what would change without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Ingest a network posture document into device evidence';

    public function handle(NetworkPostureIngestor $ingestor): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path)) {
            $this->error("No network posture document at {$path}.");

            return self::FAILURE;
        }

        try {
            $document = json_decode(
                (string) file_get_contents($path),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (Throwable $exception) {
            $this->error('The document is not valid JSON: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! is_array($document)) {
            $this->error('The document must be a JSON object.');

            return self::FAILURE;
        }

        try {
            $report = $ingestor->ingest($document, (bool) $this->option('dry-run'));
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
                ['Devices seen', $report['devices_seen']],
                ['Devices skipped', $report['devices_skipped']],
                ['Duplicate devices', $report['devices_duplicate']],
                ['Assets created', $report['assets_created']],
                ['Evidence records created', $report['evidence_records_created']],
                ['Evidence records duplicate', $report['evidence_records_duplicate']],
                ['No devices', $report['no_devices'] ? 'yes' : 'no'],
                ['Dry run', $report['dry_run'] ? 'yes' : 'no'],
            ]
        );

        if ($report['no_devices']) {
            $this->warn('The document named no devices. The run is recorded as Unknown, not as a clean estate.');
        }

        $this->info($report['dry_run'] ? 'Dry run: nothing was written.' : 'Network posture ingested.');

        return self::SUCCESS;
    }
}
