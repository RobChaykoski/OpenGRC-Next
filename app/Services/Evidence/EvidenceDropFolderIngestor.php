<?php

namespace App\Services\Evidence;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Process evidence artefacts dropped in a private folder, then move them out.
 *
 * The scheduled path is a directory scan, not a push endpoint: the operator
 * owns transport into the folder. Only regular files with an accepted
 * extension are read. Symlinks are skipped and oversized files are rejected
 * before the caller parses them. A successful file moves to `processed`; a
 * failed file moves to `failed` with a `.error.txt` sidecar so the next run
 * does not retry it forever.
 */
final class EvidenceDropFolderIngestor
{
    /**
     * @param  list<string>  $extensions  Lowercase extensions without the dot.
     * @param  callable(string $path, bool $dryRun): mixed  $ingest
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
        array $extensions,
        callable $ingest,
        bool $dryRun = false,
        int $limit = 100,
        int $maxBytes = 10_485_760,
        string $label = 'Evidence file',
        string $logPrefix = 'Evidence document',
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

        $extensions = array_map(
            static fn (string $extension): string => strtolower(ltrim($extension, '.')),
            $extensions,
        );

        $entries = @scandir($incoming);

        if ($entries === false) {
            return $report;
        }

        $files = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));

            if (! in_array($extension, $extensions, true)) {
                continue;
            }

            $files[] = rtrim($incoming, '/\\').DIRECTORY_SEPARATOR.$entry;
        }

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
                $this->fail($report, $file, $name, $failed, $dryRun, $label, $logPrefix, 'File is larger than the ingest cap or unreadable.');

                continue;
            }

            try {
                $ingest($file, $dryRun);
                $report['ingested']++;

                if (! $dryRun) {
                    $this->move($file, $processed);
                    $report['processed'][] = $name;
                }
            } catch (Throwable $exception) {
                $this->fail($report, $file, $name, $failed, $dryRun, $label, $logPrefix, $exception->getMessage());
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
        string $label,
        string $logPrefix,
        string $message,
    ): void {
        $report['failed']++;
        $report['errors'][$name] = $message;

        Log::warning($logPrefix.' failed', [
            'file' => $name,
            'error' => $message,
        ]);

        if ($dryRun) {
            return;
        }

        try {
            $destination = $this->move($file, $failedDirectory);
            $this->writeError($failedDirectory, basename($destination), $label.' rejected: '.$message);
        } catch (Throwable $exception) {
            Log::error($logPrefix.' could not be moved to the failed directory', [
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
                .'.'.($info['extension'] ?? 'file');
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
