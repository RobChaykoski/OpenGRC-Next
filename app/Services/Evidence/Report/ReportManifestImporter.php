<?php

namespace App\Services\Evidence\Report;

use App\Enums\ControlStatus;
use App\Enums\DocumentClassification;
use App\Enums\EvidenceArtifactQuarantineStatus;
use App\Enums\EvidenceArtifactScanStatus;
use App\Enums\EvidenceIntegrityStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceProvenanceStatus;
use App\Enums\EvidenceQualityStatus;
use App\Enums\EvidenceSourceType;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Evidence\EvidenceHasher;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * Import a hash-verified OPNsense report manifest (ADR 0071).
 *
 * The manifest is a whitelist of report metadata: source hashes, artifact
 * hashes, template/generator versions and the reporting period. Raw report
 * content, firewall rules, logs and secrets are never accepted into the stored
 * payload. Artifact files are verified when --artifacts-dir is supplied.
 */
final class ReportManifestImporter
{
    public const SCHEMA = 'opengrc.report-manifest/v1';

    public const EVIDENCE_TYPE = 'report-manifest';

    /** @var list<string> */
    private const FORMATS = [
        'pdf', 'xlsx', 'csv', 'json', 'html', 'svg', 'docx', 'png', 'md', 'markdown',
    ];

    public function __construct(
        protected EvidenceIngestor $ingestor,
        protected EvidenceHasher $hasher,
    ) {}

    /**
     * @return array{
     *     source: string,
     *     report_id: string|null,
     *     report_type: string|null,
     *     generated_at: string|null,
     *     artifacts_verified: bool|null,
     *     created: int,
     *     duplicate: int,
     *     failed: int,
     *     hash_verified: bool,
     *     dry_run: bool,
     *     warnings: array<int, string>,
     *     errors: array<int, string>
     * }
     */
    public function import(
        string $json,
        string $sourceName,
        ?string $controlCode = null,
        ?string $assetIdentifier = null,
        ?string $expectedSha256 = null,
        bool $allowUnhashed = false,
        bool $dryRun = false,
        ?string $artifactsDir = null,
    ): array {
        $report = [
            'source' => $sourceName,
            'report_id' => null,
            'report_type' => null,
            'generated_at' => null,
            'artifacts_verified' => null,
            'created' => 0,
            'duplicate' => 0,
            'failed' => 0,
            'hash_verified' => false,
            'dry_run' => $dryRun,
            'warnings' => [],
            'errors' => [],
        ];

        $fileHash = hash('sha256', $json);

        if ($expectedSha256 !== null) {
            if (preg_match('/^[a-f0-9]{64}$/', $expectedSha256) !== 1) {
                $report['failed'] = 1;
                $report['errors'][] = 'The expected SHA-256 must be 64 lowercase hex characters.';

                return $report;
            }

            if (! hash_equals($expectedSha256, $fileHash)) {
                $report['failed'] = 1;
                $report['errors'][] = 'The manifest file SHA-256 does not match the expected value.';

                return $report;
            }

            $report['hash_verified'] = true;
        } elseif (! $allowUnhashed) {
            $report['failed'] = 1;
            $report['errors'][] = 'A manifest file SHA-256 is required. Pass --sha256, or use --allow-unhashed to store the manifest as low confidence.';

            return $report;
        } else {
            $report['warnings'][] = 'The manifest is unhashed. It is stored with low confidence; authenticity is not established.';
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $report['failed'] = 1;
            $report['errors'][] = 'The manifest is not valid JSON.';

            return $report;
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            $report['failed'] = 1;
            $report['errors'][] = 'The manifest must be a JSON object.';

            return $report;
        }

        $summary = $this->normalise($decoded, $report['errors']);

        if ($summary === null) {
            $report['failed'] = 1;

            return $report;
        }

        if ($artifactsDir !== null) {
            $artifactErrors = $this->verifyArtifacts($artifactsDir, $summary['artifacts']);

            if ($artifactErrors !== []) {
                $report['failed'] = 1;
                $report['errors'] = array_merge($report['errors'], $artifactErrors);

                return $report;
            }

            $report['artifacts_verified'] = true;
        } else {
            $report['warnings'][] = 'Artifact files were not supplied; hashes are recorded from the manifest only.';
        }

        $report['report_id'] = $summary['report_id'];
        $report['report_type'] = $summary['report_type'];
        $report['generated_at'] = $summary['generated_at'];

        $report['warnings'] = array_values(array_unique(array_merge(
            $report['warnings'],
            $summary['warnings'],
        )));

        $externalId = 'report-manifest:'.$summary['report_id'];
        $source = null;
        $job = null;

        if ($dryRun) {
            $report['duplicate'] = $this->duplicateCount($sourceName, $externalId);
            $report['warnings'][] = 'Dry run: no source, job or evidence record was written.';
        } else {
            try {
                $source = $this->resolveSource($sourceName);
            } catch (RuntimeException $exception) {
                $report['failed'] = 1;
                $report['errors'][] = $exception->getMessage();

                return $report;
            }

            $job = EvidenceJob::create([
                'source_id' => $source->getKey(),
                'status' => EvidenceJobStatus::Running,
                'started_at' => now(),
                'records_seen' => 1,
            ]);

            $existing = EvidenceRecord::query()
                ->where('source_id', $source->getKey())
                ->where('external_id', $externalId)
                ->first();

            if ($existing instanceof EvidenceRecord) {
                $report['duplicate'] = 1;
                $report['warnings'][] = 'A report manifest with this report_id already exists.';
                $job->forceFill(['records_duplicate' => 1])->save();
                $job->markCompleted();
                $source->recordCollectionSuccess();

                return $report;
            }
        }

        $payload = [
            'source' => 'report-manifest',
            'schema' => self::SCHEMA,
            'report_id' => $summary['report_id'],
            'request_id' => $summary['request_id'],
            'report_type' => $summary['report_type'],
            'generated_at' => $summary['generated_at'],
            'generator' => $summary['generator'],
            'period' => $summary['period'],
            'template' => $summary['template'],
            'sources' => $summary['sources'],
            'artifacts' => $summary['artifacts'],
            'redaction' => $summary['redaction'],
            'archived_at' => $summary['archived_at'],
            'retention_until' => $summary['retention_until'],
            'verification' => [
                'manifest_sha256' => $report['hash_verified'] ? $fileHash : null,
                'manifest_hash_verified' => $report['hash_verified'],
                'confidence' => $report['hash_verified'] ? 'medium' : 'low',
                'artifacts_verified' => $report['artifacts_verified'],
            ],
            'received_at' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
        ];

        if ($dryRun || ! $source instanceof EvidenceSource || ! $job instanceof EvidenceJob) {
            return $report;
        }

        try {
            $record = $this->ingestor->ingest(
                $source,
                $job,
                new NormalisedEvidence(
                    externalId: $externalId,
                    evidenceType: self::EVIDENCE_TYPE,
                    status: ControlStatus::Unknown,
                    collectedAt: $summary['collected_at'],
                    payload: $payload,
                    controlIdentifier: $controlCode,
                    assetIdentifier: $assetIdentifier,
                    observedAt: $summary['collected_at'],
                    provenanceStatus: EvidenceProvenanceStatus::Imported,
                    qualityStatus: $report['hash_verified'] ? EvidenceQualityStatus::Valid : EvidenceQualityStatus::Questionable,
                    integrityStatus: $report['hash_verified'] ? EvidenceIntegrityStatus::Verified : EvidenceIntegrityStatus::Unverified,
                    classification: DocumentClassification::Internal,
                ),
            );
        } catch (Throwable $exception) {
            $job->forceFill(['records_failed' => 1])->save();
            $job->markFailed($exception->getMessage());
            $source->recordCollectionFailure();

            $report['failed'] = 1;
            $report['errors'][] = $exception->getMessage();

            return $report;
        }

        if ($record->wasRecentlyCreated) {
            $report['created'] = 1;
            $job->forceFill(['records_created' => 1])->save();
            $this->recordArtifactMetadata($record, $summary['artifacts'], $report['artifacts_verified'] === true);
        } else {
            $report['duplicate'] = 1;
            $job->forceFill(['records_duplicate' => 1])->save();
        }

        $job->markCompleted();
        $source->recordCollectionSuccess();

        return $report;
    }

    /**
     * Record manifest artifact metadata without copying raw report bytes.
     *
     * @param  array<int, array{format: string, path: string, mime: string, bytes: int, sha256: string}>  $artifacts
     */
    private function recordArtifactMetadata(EvidenceRecord $record, array $artifacts, bool $verified): void
    {
        foreach ($artifacts as $artifact) {
            EvidenceArtifact::query()->firstOrCreate(
                [
                    'evidence_record_id' => $record->getKey(),
                    'sha256' => $artifact['sha256'],
                ],
                [
                    'asset_id' => $record->asset_id,
                    'disk' => 'private',
                    'path' => null,
                    'original_name' => $artifact['path'],
                    'media_type' => $artifact['mime'],
                    'byte_size' => $artifact['bytes'],
                    'integrity_status' => $verified ? EvidenceIntegrityStatus::Verified : EvidenceIntegrityStatus::Unverified,
                    'malware_scan_status' => EvidenceArtifactScanStatus::Unknown,
                    'quarantine_status' => EvidenceArtifactQuarantineStatus::Normal,
                    'classification' => DocumentClassification::Internal,
                    'legal_hold_status' => false,
                ],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $errors
     * @return array<string, mixed>|null
     */
    private function normalise(array $input, array &$errors): ?array
    {
        if (($input['schema'] ?? null) !== self::SCHEMA) {
            $errors[] = 'The schema is not '.self::SCHEMA.'.';

            return null;
        }

        $warnings = [];
        $reportId = $this->string($input['report_id'] ?? null, 128);
        $requestId = $this->string($input['request_id'] ?? null, 128);
        $reportType = $this->string($input['report_type'] ?? null, 128);
        $generatedAt = $this->timestamp($input['generated_at'] ?? null);

        if ($reportId === null) {
            $errors[] = 'report_id is required.';
        }
        if ($requestId === null) {
            $errors[] = 'request_id is required.';
        }
        if ($reportType === null) {
            $errors[] = 'report_type is required.';
        }
        if ($generatedAt === null) {
            $errors[] = 'generated_at must be an ISO-8601 timestamp.';
        }

        $generator = $this->versioned($input['generator'] ?? null, 'generator', ['name' => 64, 'version' => 32], $errors);
        $template = $this->versioned($input['template'] ?? null, 'template', ['name' => 128, 'version' => 64], $errors);

        $periodInput = $input['period'] ?? null;
        $period = null;

        if (! is_array($periodInput)) {
            $errors[] = 'period must be an object with from, to and display_timezone.';
        } else {
            $from = $this->timestamp($periodInput['from'] ?? null);
            $to = $this->timestamp($periodInput['to'] ?? null);
            $displayTimezone = $this->string($periodInput['display_timezone'] ?? null, 64);

            if ($from === null || $to === null) {
                $errors[] = 'period.from and period.to must be ISO-8601 timestamps.';
            } elseif ($to->lt($from)) {
                $errors[] = 'period.to must not precede period.from.';
            }

            if ($displayTimezone === null || ! $this->validTimezone($displayTimezone)) {
                $errors[] = 'period.display_timezone must be a valid timezone identifier.';
            }

            if ($from !== null && $to !== null && $displayTimezone !== null) {
                $period = [
                    'from' => $from->toIso8601ZuluString(),
                    'to' => $to->toIso8601ZuluString(),
                    'display_timezone' => $displayTimezone,
                ];
            }
        }

        $sources = $this->sources($input['sources'] ?? null, $errors);
        $artifacts = $this->artifacts($input['artifacts'] ?? null, $errors);

        $redactionInput = $input['redaction'] ?? null;
        $redaction = null;

        if (! is_array($redactionInput)) {
            $errors[] = 'redaction must be an object with applied and profile.';
        } else {
            $profile = $this->string($redactionInput['profile'] ?? null, 64);

            if (($redactionInput['applied'] ?? null) !== true) {
                $errors[] = 'redaction.applied must be true before a report manifest can be imported.';
            }
            if ($profile === null) {
                $errors[] = 'redaction.profile is required.';
            }
            if (($redactionInput['applied'] ?? null) === true && $profile !== null) {
                $redaction = ['applied' => true, 'profile' => $profile];
            }
        }

        $archivedAt = null;
        if (($input['archived_at'] ?? null) !== null) {
            $archivedAt = $this->timestamp($input['archived_at']);
            if ($archivedAt === null) {
                $errors[] = 'archived_at must be an ISO-8601 timestamp when provided.';
            }
        }

        $retentionUntil = null;
        if (($input['retention_until'] ?? null) !== null) {
            $retentionUntil = $this->timestamp($input['retention_until']);
            if ($retentionUntil === null) {
                $errors[] = 'retention_until must be an ISO-8601 timestamp when provided.';
            }
        }

        if ($errors !== []) {
            return null;
        }

        return [
            'report_id' => $reportId,
            'request_id' => $requestId,
            'report_type' => $reportType,
            'generated_at' => $generatedAt->toIso8601ZuluString(),
            'collected_at' => $generatedAt,
            'generator' => $generator,
            'period' => $period,
            'template' => $template,
            'sources' => $sources,
            'artifacts' => $artifacts,
            'redaction' => $redaction,
            'archived_at' => $archivedAt?->toIso8601ZuluString(),
            'retention_until' => $retentionUntil?->toIso8601ZuluString(),
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, int>  $fields
     * @param  array<int, string>  $errors
     * @return array<string, string>|null
     */
    private function versioned(mixed $value, string $label, array $fields, array &$errors): ?array
    {
        if (! is_array($value)) {
            $errors[] = "{$label} must be an object.";

            return null;
        }

        $result = [];
        foreach ($fields as $field => $cap) {
            $item = $this->string($value[$field] ?? null, $cap);
            if ($item === null) {
                $errors[] = "{$label}.{$field} is required.";
            } else {
                $result[$field] = $item;
            }
        }

        return count($result) === count($fields) ? $result : null;
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<int, array{type: string, id: string, captured_at: string, sha256: string}>
     */
    private function sources(mixed $value, array &$errors): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value) === false) {
            $errors[] = 'sources must be a non-empty array.';

            return [];
        }

        $sources = [];
        foreach (array_slice($value, 0, 50) as $index => $item) {
            if (! is_array($item)) {
                $errors[] = "sources[{$index}] must be an object.";

                continue;
            }

            $type = $this->string($item['type'] ?? null, 64);
            $id = $this->string($item['id'] ?? null, 128);
            $capturedAt = $this->timestamp($item['captured_at'] ?? null);
            $sha = $this->sha256($item['sha256'] ?? null);

            if ($type === null || $id === null || $capturedAt === null || $sha === null) {
                $errors[] = "sources[{$index}] needs type, id, captured_at and a 64-hex sha256.";

                continue;
            }

            $sources[] = [
                'type' => $type,
                'id' => $id,
                'captured_at' => $capturedAt->toIso8601ZuluString(),
                'sha256' => $sha,
            ];
        }

        if (count($value) > 50) {
            $errors[] = 'sources must contain at most 50 entries.';
        }

        return $sources;
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<int, array{format: string, path: string, mime: string, bytes: int, sha256: string}>
     */
    private function artifacts(mixed $value, array &$errors): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value) === false) {
            $errors[] = 'artifacts must be a non-empty array.';

            return [];
        }

        $artifacts = [];
        $paths = [];

        foreach (array_slice($value, 0, 50) as $index => $item) {
            if (! is_array($item)) {
                $errors[] = "artifacts[{$index}] must be an object.";

                continue;
            }

            $format = strtolower((string) $this->string($item['format'] ?? null, 32));
            $path = $this->safePath($item['path'] ?? null);
            $mime = $this->string($item['mime'] ?? null, 128);
            $bytes = $item['bytes'] ?? null;
            $sha = $this->sha256($item['sha256'] ?? null);

            if (! in_array($format, self::FORMATS, true)) {
                $errors[] = "artifacts[{$index}].format is not supported.";
            }
            if ($path === null) {
                $errors[] = "artifacts[{$index}].path must be a safe relative path.";
            }
            if ($mime === null) {
                $errors[] = "artifacts[{$index}].mime is required.";
            }
            if (! is_int($bytes) || $bytes < 0) {
                $errors[] = "artifacts[{$index}].bytes must be a non-negative integer.";
            }
            if ($sha === null) {
                $errors[] = "artifacts[{$index}].sha256 must be 64 hex characters.";
            }

            if ($path !== null) {
                if (isset($paths[$path])) {
                    $errors[] = "artifacts[{$index}].path is duplicated.";
                }
                $paths[$path] = true;
            }

            if ($format !== '' && $path !== null && $mime !== null && is_int($bytes) && $bytes >= 0 && $sha !== null) {
                $artifacts[] = [
                    'format' => $format,
                    'path' => $path,
                    'mime' => $mime,
                    'bytes' => $bytes,
                    'sha256' => $sha,
                ];
            }
        }

        if (count($value) > 50) {
            $errors[] = 'artifacts must contain at most 50 entries.';
        }

        return $artifacts;
    }

    /**
     * @param  array<int, array{path: string, sha256: string}>  $artifacts
     * @return array<int, string>
     */
    private function verifyArtifacts(string $directory, array $artifacts): array
    {
        $base = realpath($directory);

        if ($base === false || ! is_dir($base)) {
            return ['The artifacts directory is not a readable directory.'];
        }

        $errors = [];

        foreach ($artifacts as $artifact) {
            $path = realpath($base.DIRECTORY_SEPARATOR.$artifact['path']);

            if ($path === false || ! is_file($path) || ! str_starts_with($path, $base.DIRECTORY_SEPARATOR)) {
                $errors[] = "Artifact file is missing or outside the artifacts directory: {$artifact['path']}";

                continue;
            }

            $actual = hash_file('sha256', $path);

            if ($actual === false || ! hash_equals($artifact['sha256'], strtolower($actual))) {
                $errors[] = "Artifact SHA-256 does not match the manifest: {$artifact['path']}";
            }
        }

        return $errors;
    }

    private function safePath(mixed $value): ?string
    {
        $path = $this->string($value, 512);

        if ($path === null) {
            return null;
        }

        if (str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return null;
        }

        if (preg_match('/^[A-Za-z]:/', $path) === 1) {
            return null;
        }

        if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            return null;
        }

        return $path;
    }

    private function sha256(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-fA-F0-9]{64}$/', $value) === 1
            ? strtolower($value)
            : null;
    }

    private function validTimezone(string $timezone): bool
    {
        try {
            new DateTimeZone($timezone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function timestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function string(mixed $value, int $cap): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $cap) : null;
    }

    private function resolveSource(string $sourceName): EvidenceSource
    {
        $source = EvidenceSource::query()->where('name', $sourceName)->first();

        if ($source instanceof EvidenceSource) {
            if ($source->type !== EvidenceSourceType::ReportManifest) {
                throw new RuntimeException("The source {$sourceName} is not a report-manifest source.");
            }

            return $source;
        }

        return EvidenceSource::create([
            'name' => $sourceName,
            'type' => EvidenceSourceType::ReportManifest,
            'enabled' => false,
            'owner_id' => null,
        ]);
    }

    private function duplicateCount(string $sourceName, string $externalId): int
    {
        $source = EvidenceSource::query()->where('name', $sourceName)->first();

        if (! $source instanceof EvidenceSource) {
            return 0;
        }

        return EvidenceRecord::query()
            ->where('source_id', $source->getKey())
            ->where('external_id', $externalId)
            ->count();
    }
}
