<?php

namespace App\Services\Stig;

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
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Ingest STIG evidence: a `.ckl` checklist or an XCCDF SCAP result.
 *
 * One record per (asset, benchmark, capture). The record status is Unknown:
 * ingestion is not the verdict, a validation rule is. The payload holds the
 * benchmark identity, per-check facts and a per-control summary so the same
 * evidence can be re-evaluated when a rule changes.
 *
 * Re-ingesting the same content is a no-op: identity is the source, the
 * external id and the canonical payload digest, so copying a file or touching
 * its mtime does not create a second record.
 *
 * A checklist and a scan are separate units for the same host and benchmark.
 * Merging them by "latest" would let a partial scan erase manual results, so
 * the scan carries an `xccdf` suffix and both are evaluated. A failure in
 * either is a failure.
 */
final class StigIngestor
{
    public const SCHEMA = 'opengrc.stig/v1';

    public const EVIDENCE_TYPE = 'stig-checklist';

    public const SOURCE_NAME = 'STIG checklist';

    public function __construct(
        protected EvidenceIngestor $ingestor,
        protected EvidenceHasher $hasher,
        protected CklParser $parser,
        protected XccdfParser $xccdf,
        protected CciMap $ccis,
    ) {}

    /**
     * Ingest one `.ckl` file.
     *
     * @return array<string, mixed>
     */
    public function ingestFile(string $path, bool $dryRun = false, ?string $origin = null): array
    {
        $xml = $this->read($path, 'checklist');

        $modified = filemtime($path);

        return $this->ingest(
            $xml,
            basename($path),
            $modified === false ? null : CarbonImmutable::createFromTimestamp($modified)->utc(),
            $dryRun,
            $origin,
        );
    }

    /**
     * Ingest one `.ckl` document.
     *
     * @return array<string, mixed>
     */
    public function ingest(
        string $xml,
        string $filename = '',
        ?CarbonImmutable $fallbackCapturedAt = null,
        bool $dryRun = false,
        ?string $origin = null,
    ): array {
        $origin = $this->origin($origin);
        $documents = $this->parser->parseAll($xml);
        $reports = [];

        foreach ($documents as $parsed) {
            $reports[] = $this->writeDocument(
                $parsed,
                $xml,
                $filename,
                $parsed['captured_at'] ?? $fallbackCapturedAt ?? CarbonImmutable::now(),
                $dryRun,
                $origin,
                'ckl',
            );
        }

        if (count($reports) === 1) {
            return $reports[0];
        }

        $benchmarks = array_values(array_unique(array_column($reports, 'benchmark')));
        $slugs = array_values(array_unique(array_column($reports, 'benchmark_slug')));

        return [
            'format' => 'ckl',
            'source' => (string) config('stig.source_name', self::SOURCE_NAME),
            'benchmark' => implode(', ', $benchmarks),
            'benchmark_slug' => count($slugs) === 1 ? $slugs[0] : null,
            'benchmark_reviewed' => ! in_array(false, array_column($reports, 'benchmark_reviewed'), true),
            'hostname' => $reports[0]['hostname'],
            'checks_seen' => array_sum(array_column($reports, 'checks_seen')),
            'checks_duplicate' => array_sum(array_column($reports, 'checks_duplicate')),
            'controls_linked' => array_sum(array_column($reports, 'controls_linked')),
            'checks_linked' => array_sum(array_column($reports, 'checks_linked')),
            'checks_unlinked' => array_sum(array_column($reports, 'checks_unlinked')),
            'unlinked_cci_count' => array_sum(array_column($reports, 'unlinked_cci_count')),
            'assets_created' => array_sum(array_column($reports, 'assets_created')),
            'evidence_records_created' => array_sum(array_column($reports, 'evidence_records_created')),
            'evidence_records_duplicate' => array_sum(array_column($reports, 'evidence_records_duplicate')),
            'coverage' => null,
            'dry_run' => $dryRun,
            'records' => $reports,
        ];
    }

    /**
     * Ingest one XCCDF SCAP result, one record per target.
     *
     * @return array<string, mixed>
     */
    public function ingestXccdfFile(string $path, bool $dryRun = false, ?string $origin = 'scan'): array
    {
        $xml = $this->read($path, 'XCCDF result');
        $parsed = $this->xccdf->parse($xml);
        $origin = $this->origin($origin ?? 'scan');
        $sha256 = hash('sha256', $xml);

        $reports = [];
        $totals = [
            'format' => 'xccdf',
            'source' => (string) config('stig.source_name', self::SOURCE_NAME),
            'benchmark' => $parsed['benchmark']['title'],
            'benchmark_slug' => null,
            'benchmark_reviewed' => false,
            'targets' => 0,
            'targets_skipped' => (int) ($parsed['skipped_targets'] ?? 0),
            'checks_seen' => 0,
            'checks_unlinked' => 0,
            'controls_linked' => 0,
            'unlinked_cci_count' => 0,
            'assets_created' => 0,
            'evidence_records_created' => 0,
            'evidence_records_duplicate' => 0,
            'coverage' => [
                'benchmark_rules' => (int) ($parsed['benchmark']['rules'] ?? 0),
                'scanned_rules' => 0,
            ],
            'dry_run' => $dryRun,
        ];

        foreach ($parsed['targets'] as $target) {
            $document = [
                'benchmark' => [
                    'title' => $parsed['benchmark']['title'],
                    'version' => $parsed['benchmark']['version'],
                    'release' => $parsed['benchmark']['release'],
                ],
                'asset' => [
                    'hostname' => $target['target'],
                    'ip' => null,
                    'mac' => null,
                    'fqdn' => null,
                    'marking' => null,
                ],
                'checks' => $target['checks'],
                'duplicates' => $target['duplicates'],
                'captured_at' => $target['captured_at'],
            ];

            $report = $this->writeDocument(
                $document,
                $xml,
                basename($path),
                $target['captured_at'] ?? CarbonImmutable::now(),
                $dryRun,
                $origin,
                'xccdf',
                [
                    'coverage' => [
                        'benchmark_rules' => (int) ($parsed['benchmark']['rules'] ?? 0),
                        'scanned_rules' => (int) $target['scanned'],
                    ],
                ],
                $sha256,
            );

            $reports[] = $report;

            $totals['targets']++;
            $totals['benchmark_slug'] = $report['benchmark_slug'];
            $totals['benchmark_reviewed'] = $report['benchmark_reviewed'];
            $totals['checks_seen'] += $report['checks_seen'];
            $totals['checks_unlinked'] += $report['checks_unlinked'];
            $totals['unlinked_cci_count'] += $report['unlinked_cci_count'];
            $totals['controls_linked'] = max($totals['controls_linked'], $report['controls_linked']);
            $totals['assets_created'] += $report['assets_created'];
            $totals['evidence_records_created'] += $report['evidence_records_created'];
            $totals['evidence_records_duplicate'] += $report['evidence_records_duplicate'];
            $totals['coverage']['scanned_rules'] = max(
                $totals['coverage']['scanned_rules'],
                (int) $target['scanned'],
            );
        }

        $totals['records'] = $reports;

        return $totals;
    }

    /**
     * Write one parsed document. Shared by the checklist and scan paths.
     *
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function writeDocument(
        array $parsed,
        string $xml,
        string $filename,
        ?CarbonImmutable $capturedAt,
        bool $dryRun,
        ?string $origin,
        string $format,
        array $extra = [],
        ?string $sha256 = null,
    ): array {
        $sha256 ??= hash('sha256', $xml);
        $capturedAt ??= CarbonImmutable::now();

        $benchmark = $parsed['benchmark'];
        $identity = $this->benchmarkIdentity($benchmark['title']);
        $benchmark['slug'] = $identity['slug'];
        $benchmark['reviewed'] = $identity['reviewed'];

        $hostname = $parsed['asset']['hostname'];
        $externalId = $this->externalId($hostname, $benchmark, $format);

        /** @var array<string, array{passed: int, failed: int, unknown: int, not_applicable: int}> $controls */
        $controls = [];
        $unlinkedCcis = [];
        $unlinkedChecks = 0;

        $counts = [
            'checks' => 0,
            'not_a_finding' => 0,
            'open' => 0,
            'not_applicable' => 0,
            'not_reviewed' => 0,
            'unknown' => 0,
        ];
        $severity = ['high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];

        foreach ($parsed['checks'] as $check) {
            $counts['checks']++;
            $counts[$check['status']] = ($counts[$check['status']] ?? 0) + 1;
            $severity[$check['severity']] = ($severity[$check['severity']] ?? 0) + 1;

            $linked = false;

            foreach ($check['ccis'] as $cci) {
                $codes = $this->ccis->controls($cci);

                if ($codes === []) {
                    $unlinkedCcis[$cci] = true;

                    continue;
                }

                $linked = true;

                foreach ($codes as $code) {
                    $controls[$code] ??= [
                        'passed' => 0,
                        'failed' => 0,
                        'unknown' => 0,
                        'not_applicable' => 0,
                    ];

                    $bucket = match ($check['status']) {
                        'not_a_finding' => 'passed',
                        'open' => 'failed',
                        'not_applicable' => 'not_applicable',
                        default => 'unknown',
                    };

                    $controls[$code][$bucket]++;
                }
            }

            if (! $linked) {
                $unlinkedChecks++;
            }
        }

        ksort($controls);

        $work = function () use (
            $xml,
            $filename,
            $parsed,
            $benchmark,
            $hostname,
            $externalId,
            $capturedAt,
            $sha256,
            $counts,
            $severity,
            $controls,
            $unlinkedCcis,
            $unlinkedChecks,
            $origin,
            $dryRun,
            $format,
            $extra,
        ): array {
            $report = [
                'format' => $format,
                'source' => (string) config('stig.source_name', self::SOURCE_NAME),
                'benchmark' => $benchmark['title'],
                'benchmark_slug' => $benchmark['slug'],
                'benchmark_reviewed' => $benchmark['reviewed'],
                'hostname' => $hostname,
                'checks_seen' => $counts['checks'],
                'checks_duplicate' => (int) ($parsed['duplicates'] ?? 0),
                'controls_linked' => count($controls),
                'checks_linked' => $counts['checks'] - $unlinkedChecks,
                'checks_unlinked' => $unlinkedChecks,
                'unlinked_cci_count' => count($unlinkedCcis),
                'assets_created' => 0,
                'evidence_records_created' => 0,
                'evidence_records_duplicate' => 0,
                'coverage' => $extra['coverage'] ?? null,
                'dry_run' => $dryRun,
            ];

            $stored = false;

            if (! $dryRun) {
                $stored = $this->archive($xml, $sha256, $format);
            }

            $payload = [
                'schema' => (string) config('stig.schema', self::SCHEMA),
                'format' => $format,
                'origin' => $origin,
                'benchmark' => $benchmark,
                'asset' => $parsed['asset'],
                'source_file' => [
                    'name' => $filename === '' ? null : basename($filename),
                    'sha256' => $sha256,
                    'bytes' => strlen($xml),
                    'stored' => $stored,
                ],
                'coverage' => $extra['coverage'] ?? null,
                'counts' => $counts,
                'severity' => $severity,
                'controls' => $controls,
                'unlinked' => [
                    'checks' => $unlinkedChecks,
                    'cci_count' => count($unlinkedCcis),
                    'ccis' => array_slice(array_keys($unlinkedCcis), 0, 50),
                ],
                'checks' => $parsed['checks'],
                'mapping' => [
                    'source' => config('stig.mapping.source'),
                    'version' => config('stig.mapping.version'),
                    'status' => config('stig.mapping.status'),
                ],
            ];

            $payload = $this->ingestor->canonicalize($payload);
            $digest = $this->hasher->hash($payload);

            $source = $dryRun ? null : $this->source();

            if (! $dryRun && $source instanceof EvidenceSource) {
                $exists = EvidenceRecord::query()
                    ->where('source_id', $source->getKey())
                    ->where('external_id', $externalId)
                    ->where('payload_sha256', $digest)
                    ->exists();

                if ($exists) {
                    $report['evidence_records_duplicate']++;

                    return $report;
                }
            }

            $asset = $dryRun
                ? $this->findAsset($hostname)
                : $this->findOrCreateAsset($parsed['asset'], $hostname, $report);

            if ($dryRun || ! $source instanceof EvidenceSource) {
                return $report;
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
                    evidenceType: (string) config('stig.evidence_type', self::EVIDENCE_TYPE),
                    // A checklist is a measurement. The rule decides whether a
                    // control is effective, failed or unknown.
                    status: ControlStatus::Unknown,
                    collectedAt: $capturedAt,
                    payload: $payload,
                    assetIdentifier: $asset?->asset_tag
                        ?? $asset?->hostname
                        ?? $asset?->name
                        ?? $hostname,
                ),
            );

            $record->wasRecentlyCreated
                ? $report['evidence_records_created']++
                : $report['evidence_records_duplicate']++;

            $job->forceFill([
                'records_seen' => 1,
                'records_created' => $report['evidence_records_created'],
                'records_duplicate' => $report['evidence_records_duplicate'],
                'records_failed' => 0,
            ])->save();
            $job->markCompleted();

            $source->forceFill(['last_run_at' => now()])->save();

            return $report;
        };

        return $dryRun ? $work() : DB::transaction($work);
    }

    private function read(string $path, string $label): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("No readable {$label} at {$path}.");
        }

        $xml = (string) file_get_contents($path);

        if ($xml === '') {
            throw new InvalidArgumentException("The {$label} at {$path} is empty.");
        }

        return $xml;
    }

    private function origin(?string $origin): ?string
    {
        if ($origin === null || $origin === '') {
            return null;
        }

        if (! in_array($origin, ['manual', 'scan'], true)) {
            throw new InvalidArgumentException('Origin must be manual or scan.');
        }

        return $origin;
    }

    /**
     * @param  array{title: string, version: string, release: string, slug: string}  $benchmark
     */
    private function externalId(string $hostname, array $benchmark, string $format): string
    {
        $version = $benchmark['version'] !== '' ? $benchmark['version'] : 'na';
        $release = $benchmark['release'] !== '' ? $benchmark['release'] : 'na';

        $id = 'stig:'.strtolower($hostname).':'.$benchmark['slug'].':'.$version.'-'.$release;

        return $format === 'xccdf' ? $id.':xccdf' : $id;
    }

    /**
     * Prefer the reviewed slug from config so a rule can scope to a benchmark.
     * A scan export often titles the same benchmark differently, so an alias is
     * matched too. An unlisted title still gets a slug and is marked unreviewed
     * in the report, so the operator knows rules will not apply yet.
     *
     * @return array{slug: string, reviewed: bool}
     */
    private function benchmarkIdentity(string $title): array
    {
        foreach ((array) config('stig.benchmarks', []) as $benchmark) {
            if (! is_array($benchmark)) {
                continue;
            }

            $titles = array_merge(
                [$benchmark['title'] ?? null],
                (array) ($benchmark['aliases'] ?? []),
            );

            if (! in_array($title, $titles, true)) {
                continue;
            }

            $slug = trim((string) ($benchmark['slug'] ?? ''));

            if ($slug !== '') {
                return ['slug' => $slug, 'reviewed' => true];
            }
        }

        return ['slug' => Str::slug($title), 'reviewed' => false];
    }

    private function archive(string $xml, string $sha256, string $format): bool
    {
        $path = $format === 'xccdf'
            ? 'stig/xccdf/'.$sha256.'.xml'
            : 'stig/ckl/'.$sha256.'.ckl';

        try {
            return (bool) Storage::disk('private')->put($path, $xml);
        } catch (Throwable) {
            return false;
        }
    }

    private function source(): EvidenceSource
    {
        $source = EvidenceSource::query()->firstOrCreate(
            ['name' => (string) config('stig.source_name', self::SOURCE_NAME)],
            [
                'type' => EvidenceSourceType::Stig,
                // A push source: the file arrives through the ingest command.
                // Keeping it disabled stops the scheduler looking for a
                // connector that does not exist.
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
     * @param  array{hostname: string, ip: ?string, mac: ?string, fqdn: ?string, marking: ?string}  $identity
     * @param  array<string, mixed>  $report
     */
    private function findOrCreateAsset(array $identity, string $hostname, array &$report): ?Asset
    {
        $asset = $this->findAsset($hostname);

        if ($asset instanceof Asset) {
            return $asset;
        }

        $report['assets_created']++;

        return Asset::query()->create([
            'asset_tag' => $hostname,
            'name' => $hostname,
            'hostname' => $hostname,
            'ip_address' => $identity['ip'],
            'notes' => 'Discovered by a STIG checklist. Review the owner, type and criticality.',
        ]);
    }
}
