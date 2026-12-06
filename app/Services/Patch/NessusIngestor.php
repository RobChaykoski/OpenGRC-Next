<?php

namespace App\Services\Patch;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Models\Asset;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Evidence\EvidenceHasher;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Ingest one Nessus patch scan as per-host evidence.
 *
 * One record per host. Status is Unknown: the record is a measurement, and a
 * rule decides whether the patch threshold is met. Counts by severity and the
 * plugin identifiers are kept; plugin text stays in the archived file.
 */
final class NessusIngestor
{
    public const SCHEMA = 'opengrc.nessus-patch/v1';

    public const EVIDENCE_TYPE = 'nessus-patch';

    public const SOURCE_NAME = 'Nessus patch scan';

    public function __construct(
        protected EvidenceIngestor $ingestor,
        protected EvidenceHasher $hasher,
        protected NessusParser $parser,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function ingestFile(string $path, bool $dryRun = false): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("No readable Nessus scan at {$path}.");
        }

        $xml = (string) file_get_contents($path);

        if ($xml === '') {
            throw new InvalidArgumentException("The Nessus scan at {$path} is empty.");
        }

        $modified = filemtime($path);

        return $this->ingest(
            $xml,
            basename($path),
            $modified === false ? null : CarbonImmutable::createFromTimestamp($modified)->utc(),
            $dryRun,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function ingest(
        string $xml,
        string $filename = '',
        ?CarbonImmutable $fallbackCapturedAt = null,
        bool $dryRun = false,
    ): array {
        $parsed = $this->parser->parse($xml);
        $sha256 = hash('sha256', $xml);

        $report = [
            'format' => 'nessus',
            'source' => (string) config('patch.source_name', self::SOURCE_NAME),
            'report' => $parsed['report'],
            'hosts' => 0,
            'hosts_skipped' => 0,
            'items' => 0,
            'counts' => ['info' => 0, 'low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0],
            'assets_created' => 0,
            'evidence_records_created' => 0,
            'evidence_records_duplicate' => 0,
            'dry_run' => $dryRun,
        ];

        foreach ($parsed['hosts'] as $host) {
            $written = $this->writeHost(
                $host,
                $parsed['report'],
                $xml,
                $sha256,
                $filename,
                $fallbackCapturedAt,
                $dryRun,
            );

            $report['hosts']++;
            $report['items'] += $host['items'];
            $report['assets_created'] += $written['assets_created'];
            $report['evidence_records_created'] += $written['created'];
            $report['evidence_records_duplicate'] += $written['duplicate'];

            foreach ($host['counts'] as $severity => $count) {
                $report['counts'][$severity] += $count;
            }
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $host
     * @return array{assets_created: int, created: int, duplicate: int}
     */
    private function writeHost(
        array $host,
        string $reportName,
        string $xml,
        string $sha256,
        string $filename,
        ?CarbonImmutable $fallbackCapturedAt,
        bool $dryRun,
    ): array {
        $hostname = $host['hostname'];
        $capturedAt = $host['captured_at'] ?? $fallbackCapturedAt ?? CarbonImmutable::now();

        $work = function () use (
            $host,
            $reportName,
            $xml,
            $sha256,
            $filename,
            $hostname,
            $capturedAt,
            $dryRun,
        ): array {
            $result = ['assets_created' => 0, 'created' => 0, 'duplicate' => 0];

            $stored = false;

            if (! $dryRun) {
                $stored = $this->archive($xml, $sha256);
            }

            $payload = [
                'schema' => (string) config('patch.schema', self::SCHEMA),
                'report' => $reportName,
                'asset' => [
                    'hostname' => $host['hostname'],
                    'ip' => $host['ip'],
                    'fqdn' => $host['fqdn'],
                    'os' => $host['os'],
                ],
                'source_file' => [
                    'name' => $filename === '' ? null : basename($filename),
                    'sha256' => $sha256,
                    'bytes' => strlen($xml),
                    'stored' => $stored,
                ],
                'counts' => $host['counts'],
                'plugins' => $host['plugins'],
            ];

            $payload = $this->ingestor->canonicalize($payload);
            $digest = $this->hasher->hash($payload);
            $externalId = 'nessus:'.strtolower($hostname);

            $source = $dryRun ? null : $this->source();

            if (! $dryRun && $source instanceof EvidenceSource) {
                $exists = EvidenceRecord::query()
                    ->where('source_id', $source->getKey())
                    ->where('external_id', $externalId)
                    ->where('payload_sha256', $digest)
                    ->exists();

                if ($exists) {
                    $result['duplicate']++;

                    return $result;
                }
            }

            $asset = $dryRun
                ? $this->findAsset($hostname)
                : $this->findOrCreateAsset($host, $hostname, $result);

            if ($dryRun || ! $source instanceof EvidenceSource) {
                return $result;
            }

            $job = EvidenceJob::query()->create([
                'source_id' => $source->getKey(),
                'status' => EvidenceJobStatus::Queued,
            ]);
            $job->markRunning();

            $record = $this->ingestor->ingest(
                $source,
                $job,
                new NormalisedEvidence(
                    externalId: $externalId,
                    evidenceType: (string) config('patch.evidence_type', self::EVIDENCE_TYPE),
                    status: ControlStatus::Unknown,
                    collectedAt: $capturedAt,
                    payload: $payload,
                    assetIdentifier: $asset?->asset_tag
                        ?? $asset?->hostname
                        ?? $asset?->name
                        ?? $hostname,
                ),
            );

            $record->wasRecentlyCreated ? $result['created']++ : $result['duplicate']++;

            $job->forceFill([
                'records_seen' => 1,
                'records_created' => $result['created'],
                'records_duplicate' => $result['duplicate'],
                'records_failed' => 0,
            ])->save();
            $job->markCompleted();

            $source->forceFill(['last_run_at' => now()])->save();

            return $result;
        };

        return $dryRun ? $work() : DB::transaction($work);
    }

    private function archive(string $xml, string $sha256): bool
    {
        try {
            return (bool) Storage::disk('private')->put('patch/nessus/'.$sha256.'.nessus', $xml);
        } catch (Throwable) {
            return false;
        }
    }

    private function source(): EvidenceSource
    {
        $source = EvidenceSource::query()->firstOrCreate(
            ['name' => (string) config('patch.source_name', self::SOURCE_NAME)],
            [
                'type' => EvidenceSourceType::Nessus,
                'enabled' => false,
                'configuration' => [],
            ],
        );

        if ($source->enabled) {
            $source->forceFill(['enabled' => false])->save();
        }

        return $source;
    }

    private function findAsset(string $hostname): ?Asset
    {
        return Asset::query()
            ->where('asset_tag', $hostname)
            ->orWhere('hostname', $hostname)
            ->orWhere('name', $hostname)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $host
     * @param  array<string, mixed>  $result
     */
    private function findOrCreateAsset(array $host, string $hostname, array &$result): ?Asset
    {
        $asset = $this->findAsset($hostname);

        if ($asset instanceof Asset) {
            return $asset;
        }

        $result['assets_created']++;

        return Asset::query()->create([
            'asset_tag' => $hostname,
            'name' => $hostname,
            'hostname' => $hostname,
            'ip_address' => $host['ip'],
            'operating_system' => $host['os'],
            'notes' => 'Discovered by a Nessus patch scan. Review the owner, type and criticality.',
        ]);
    }
}
