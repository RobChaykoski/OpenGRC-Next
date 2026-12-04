<?php

namespace App\Services\Network;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Ingest every JSON document dropped in a directory, then move it out.
 *
 * This is the scheduled path for an operator or a collector host that copies a
 * document into a private drop folder. It is deliberately a directory scan, not
 * a push endpoint: no request reaches the application, and the operator still
 * owns the file transport.
 *
 * A file is read only if it is a regular `*.json` file, not a symlink, and under
 * the size cap. A failed file is moved aside with an error sidecar so the next
 * run does not retry it forever.
 */
final class NetworkPostureDirectoryIngestor
{
    public function __construct(private readonly NetworkPostureIngestor $ingestor) {}

    /**
     * @return array{
     *     dry_run: bool,
     *     scanned: int,
     *     ingested: int,
     *     failed: int,
     *     skipped: int,
     *     processed: list<string>,
     *     errors: array<string, string>
     * }
     */
    public function ingest(
        string $incoming,
        string $processed,
        string $failed,
        bool $dryRun = false,
        int $limit = 100,
        int $maxBytes = 10_485_760,
    ): array {
        $report = [
            'dry_run' => $dryRun,
            'scanned' => 0,
            'ingested' => 0,
            'failed' => 0,
            'skipped' => 0,
            'processed' => [],
            'errors' => [],
        ];

        if (! is_dir($incoming)) {
            return $report;
        }

        $files = glob(rtrim($incoming, '/\\').DIRECTORY_SEPARATOR.'*.json') ?: [];

        usort($files, function (string $left, string $right): int {
            $leftTime = @filemtime($left) ?: 0;
            $rightTime = @filemtime($right) ?: 0;

            return [$leftTime, $left] <=> [$rightTime, $right];
        });

        $limit = max(1, min(1000, $limit));

        foreach (array_slice($files, 0, $limit) as $file) {
            $report['scanned']++;
            $name = basename($file);

            // A symlink in the drop folder could point anywhere on the host.
            if (is_link($file) || ! is_file($file)) {
                $report['skipped']++;

                continue;
            }

            $size = @filesize($file);

            if ($size === false || $size > $maxBytes) {
                $this->fail($report, $file, $name, $failed, $dryRun, 'File is larger than the ingest cap or unreadable.');

                continue;
            }

            try {
                $raw = file_get_contents($file);

                if ($raw === false) {
                    throw new RuntimeException('The file could not be read.');
                }

                $document = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

                if (! is_array($document)) {
                    throw new RuntimeException('The document must be a JSON object.');
                }

                $this->ingestor->ingest($document, $dryRun);
                $report['ingested']++;

                if (! $dryRun) {
                    $this->move($file, $processed);
                    $report['processed'][] = $name;
                }
            } catch (Throwable $exception) {
                $this->fail($report, $file, $name, $failed, $dryRun, $exception->getMessage());
            }
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function fail(
        array &$report,
        string $file,
        string $name,
        string $failedDirectory,
        bool $dryRun,
        string $message,
    ): void {
        $report['failed']++;
        $report['errors'][$name] = $message;

        Log::warning('Network posture document failed', [
            'file' => $name,
            'error' => $message,
        ]);

        if ($dryRun) {
            return;
        }

        try {
            $destination = $this->move($file, $failedDirectory);
            $this->writeError($failedDirectory, basename($destination), $message);
        } catch (Throwable $exception) {
            Log::error('Network posture document could not be moved to the failed directory', [
                'file' => $name,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function move(string $file, string $directory): string
    {
        $this->ensureDirectory($directory);

        $name = basename($file);
        $destination = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$name;

        if (file_exists($destination)) {
            $info = pathinfo($name);
            $destination = rtrim($directory, '/\\').DIRECTORY_SEPARATOR
                .($info['filename'] ?? 'document').'.'.now()->format('YmdHis')
                .'.'.($info['extension'] ?? 'json');
        }

        if (@rename($file, $destination)) {
            return $destination;
        }

        // A rename can fail across filesystems. Copy then unlink, and let the
        // caller treat a failure as an ingest failure rather than silent loss.
        if (@copy($file, $destination) && @unlink($file)) {
            return $destination;
        }

        throw new RuntimeException('Could not move '.$name.' to '.$directory.'.');
    }

    private function writeError(string $directory, string $name, string $message): void
    {
        $this->ensureDirectory($directory);

        @file_put_contents(
            rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$name.'.error.txt',
            now()->toIso8601String().' '.$message.PHP_EOL,
            FILE_APPEND,
        );
    }

    private function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create '.$directory.'.');
        }
    }
}
