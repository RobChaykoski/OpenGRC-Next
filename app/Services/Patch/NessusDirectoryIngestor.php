<?php

namespace App\Services\Patch;

use App\Services\Evidence\EvidenceDropFolderIngestor;

/**
 * Ingest every Nessus patch scan waiting in the private drop folder.
 */
final class NessusDirectoryIngestor
{
    public function __construct(
        private readonly EvidenceDropFolderIngestor $files,
        private readonly NessusIngestor $nessus,
    ) {}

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
        int $maxBytes = 104_857_600,
    ): array {
        return $this->files->ingest(
            $incoming,
            $processed,
            $failed,
            ['nessus'],
            fn (string $path, bool $dryRun) => $this->nessus->ingestFile($path, $dryRun),
            $dryRun,
            $limit,
            $maxBytes,
            'Nessus scan',
            'Nessus scan',
        );
    }
}
