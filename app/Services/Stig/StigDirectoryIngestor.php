<?php

namespace App\Services\Stig;

use App\Services\Evidence\EvidenceDropFolderIngestor;

/**
 * Ingest every STIG checklist or XCCDF scan waiting in the private drop folder.
 *
 * The extension chooses the parser: `.ckl` is a STIG Viewer checklist, while
 * `.xml` and `.xccdf` are XCCDF SCAP results. An XCCDF file without an explicit
 * origin is treated as a scan; a checklist without an origin stays unattributed
 * attestation-level evidence.
 */
final class StigDirectoryIngestor
{
    public function __construct(
        private readonly EvidenceDropFolderIngestor $files,
        private readonly StigIngestor $stig,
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
        int $maxBytes = 26_214_400,
        ?string $origin = null,
    ): array {
        return $this->files->ingest(
            $incoming,
            $processed,
            $failed,
            ['ckl', 'xml', 'xccdf'],
            function (string $path, bool $dryRun) use ($origin): void {
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

                if ($extension === 'ckl') {
                    $this->stig->ingestFile($path, $dryRun, $origin);
                } else {
                    $this->stig->ingestXccdfFile($path, $dryRun, $origin);
                }
            },
            $dryRun,
            $limit,
            $maxBytes,
            'STIG file',
            'STIG document',
        );
    }
}
