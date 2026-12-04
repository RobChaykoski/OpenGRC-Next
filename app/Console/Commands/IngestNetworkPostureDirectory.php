<?php

namespace App\Console\Commands;

use App\Services\Network\NetworkPostureDirectoryIngestor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Ingest every network posture document in the drop folder.
 *
 * The scheduled run is the normal path. A file is moved to `processed` after a
 * successful ingest and to `failed` with a sidecar error after a bad one, so a
 * repeated run does not retry the same file. The lock stops two runs (scheduler
 * and an operator) from processing the same file at once.
 */
class IngestNetworkPostureDirectory extends Command
{
    protected $signature = 'opengrc:network:ingest:dir
                            {--path= : Incoming directory}
                            {--processed= : Directory for accepted documents}
                            {--failed= : Directory for rejected documents}
                            {--limit= : Maximum files per run}
                            {--dry-run : Report what would happen without writing or moving}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Ingest network posture documents from the drop folder';

    public function handle(NetworkPostureDirectoryIngestor $ingestor): int
    {
        $incoming = (string) ($this->option('path') ?: config('network_posture.ingest.incoming_path'));
        $processed = (string) ($this->option('processed') ?: config('network_posture.ingest.processed_path'));
        $failed = (string) ($this->option('failed') ?: config('network_posture.ingest.failed_path'));

        if ($incoming === '' || $processed === '' || $failed === '') {
            $this->error('The network posture ingest paths are not configured.');

            return self::FAILURE;
        }

        if (! is_dir($incoming)) {
            $this->warn("No incoming directory at {$incoming}; nothing to do.");

            if ($this->option('json')) {
                $this->line((string) json_encode([
                    'generated_at' => now()->toIso8601String(),
                    'dry_run' => (bool) $this->option('dry-run'),
                    'scanned' => 0,
                    'ingested' => 0,
                    'failed' => 0,
                    'skipped' => 0,
                    'processed' => [],
                    'errors' => [],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }

            return self::SUCCESS;
        }

        $lock = Cache::lock('opengrc:network:ingest:dir', 900);

        if (! $lock->get()) {
            $this->warn('Another network posture ingest is active; this run did nothing.');

            return self::SUCCESS;
        }

        try {
            $limit = (int) ($this->option('limit') ?: config('network_posture.ingest.limit', 100));

            $report = $ingestor->ingest(
                $incoming,
                $processed,
                $failed,
                (bool) $this->option('dry-run'),
                $limit,
                (int) config('network_posture.ingest.max_bytes', 10 * 1024 * 1024),
            );
        } finally {
            $lock->release();
        }

        $this->render($report);

        return $report['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function render(array $report): void
    {
        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_merge(['generated_at' => now()->toIso8601String()], $report),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            return;
        }

        $this->table(
            ['Field', 'Value'],
            [
                ['Scanned', $report['scanned']],
                ['Ingested', $report['ingested']],
                ['Failed', $report['failed']],
                ['Skipped', $report['skipped']],
                ['Dry run', $report['dry_run'] ? 'yes' : 'no'],
            ]
        );

        if ($report['errors'] !== []) {
            foreach ($report['errors'] as $name => $message) {
                $this->warn("{$name}: {$message}");
            }
        }

        $this->info($report['dry_run'] ? 'Dry run: nothing was written or moved.' : 'Directory ingest complete.');
    }
}
