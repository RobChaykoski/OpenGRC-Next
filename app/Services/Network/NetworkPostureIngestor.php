<?php

namespace App\Services\Network;

use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Models\Asset;
use App\Models\EvidenceJob;
use App\Models\EvidenceSource;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Ingest one `opengrc.network-posture/v1` document.
 *
 * A document describes a set of network devices and the normalised facts a
 * collector read from them. OpenGRC stores one evidence record per device and
 * resolves or proposes the asset; it does not judge the device here. The
 * validation rules decide whether a fact meets a control, so the same evidence
 * can be re-evaluated when a rule version changes.
 *
 * The document must not contain credentials, keys, community strings or raw
 * configuration. The collector extracts facts; it does not upload the config.
 */
final class NetworkPostureIngestor
{
    public const SCHEMA = 'opengrc.network-posture/v1';

    public const EVIDENCE_TYPE = 'network-posture';

    public const SOURCE_NAME = 'Network posture';

    public function __construct(protected EvidenceIngestor $ingestor) {}

    /**
     * @param  array<string, mixed>  $inventory
     * @return array<string, mixed>
     */
    public function ingest(array $inventory, bool $dryRun = false): array
    {
        $this->assertSchema($inventory);

        $capturedAt = $this->date($inventory['capturedAt'] ?? null)
            ?? throw new InvalidArgumentException('The network posture document needs a valid capturedAt.');

        /** @var array<int, mixed> $devices */
        $devices = $inventory['devices'] ?? null;

        if (! is_array($devices)) {
            throw new InvalidArgumentException('The network posture document needs a devices array.');
        }

        $work = function () use ($inventory, $devices, $capturedAt, $dryRun): array {
            $report = [
                'source' => self::SOURCE_NAME,
                'devices_seen' => 0,
                'devices_skipped' => 0,
                'devices_duplicate' => 0,
                'assets_created' => 0,
                'evidence_records_created' => 0,
                'evidence_records_duplicate' => 0,
                'no_devices' => $devices === [],
                'dry_run' => $dryRun,
            ];

            $source = $dryRun ? null : $this->source();

            $job = null;

            if (! $dryRun && $source instanceof EvidenceSource) {
                $job = EvidenceJob::query()->create([
                    'source_id' => $source->getKey(),
                    'status' => EvidenceJobStatus::Queued,
                ]);

                $job->markRunning();
            }

            $seen = [];

            foreach ($devices as $device) {
                if (! is_array($device)) {
                    $report['devices_skipped']++;

                    continue;
                }

                $hostname = trim((string) data_get($device, 'identity.hostname', ''));

                if ($hostname === '') {
                    $report['devices_skipped']++;

                    continue;
                }

                if (isset($seen[$hostname])) {
                    // One file that names the same device twice is a collector
                    // error. Keep the first measurement and report the rest.
                    $report['devices_duplicate']++;

                    continue;
                }

                $seen[$hostname] = true;
                $report['devices_seen']++;

                $asset = $this->findAsset($hostname);

                if ($asset === null) {
                    $report['assets_created']++;

                    if (! $dryRun) {
                        $asset = $this->createAsset($device, $hostname);
                    }
                }

                if ($dryRun || $source === null || $job === null) {
                    continue;
                }

                $record = $this->ingestor->ingest(
                    $source,
                    $job,
                    new NormalisedEvidence(
                        externalId: 'network:'.$hostname,
                        evidenceType: self::EVIDENCE_TYPE,
                        // The record is a measurement, not a verdict. A missing
                        // fact becomes Unknown when a rule evaluates it.
                        status: ControlStatus::Unknown,
                        collectedAt: $this->deviceTime($device, $capturedAt),
                        payload: $this->payload($inventory, $device),
                        // Prefer the register's own identifier so a match by
                        // management address still resolves to that asset.
                        assetIdentifier: $asset?->asset_tag
                            ?? $asset?->hostname
                            ?? $asset?->name
                            ?? $hostname,
                    ),
                );

                $record->wasRecentlyCreated
                    ? $report['evidence_records_created']++
                    : $report['evidence_records_duplicate']++;
            }

            if (! $dryRun && $devices === [] && $source instanceof EvidenceSource && $job instanceof EvidenceJob) {
                $report['no_devices'] = true;

                $record = $this->ingestor->ingest($source, $job, new NormalisedEvidence(
                    externalId: 'network:inventory',
                    evidenceType: self::EVIDENCE_TYPE,
                    status: ControlStatus::Unknown,
                    collectedAt: $capturedAt,
                    payload: [
                        'schema' => self::SCHEMA,
                        'collector' => $inventory['collector'] ?? null,
                        'reason' => 'no_devices',
                        'devices' => [],
                    ],
                ));

                $record->wasRecentlyCreated
                    ? $report['evidence_records_created']++
                    : $report['evidence_records_duplicate']++;
            }

            if ($job instanceof EvidenceJob) {
                $job->forceFill([
                    'records_seen' => $report['devices_seen'],
                    'records_created' => $report['evidence_records_created'],
                    'records_duplicate' => $report['evidence_records_duplicate'],
                    'records_failed' => $report['devices_skipped'],
                ])->save();

                $job->markCompleted();
            }

            if ($source instanceof EvidenceSource) {
                $source->forceFill(['last_run_at' => now()])->save();
            }

            return $report;
        };

        return $dryRun ? $work() : DB::transaction($work);
    }

    /**
     * @param  array<string, mixed>  $inventory
     */
    private function assertSchema(array $inventory): void
    {
        if (($inventory['schema'] ?? null) !== self::SCHEMA) {
            throw new InvalidArgumentException('Unsupported network posture schema.');
        }
    }

    private function source(): EvidenceSource
    {
        $source = EvidenceSource::query()->firstOrCreate(
            ['name' => self::SOURCE_NAME],
            [
                'type' => EvidenceSourceType::NetworkPosture,
                // This is a push source: the document arrives through the
                // ingest command. Keeping it disabled stops the scheduled
                // collector looking for a connector that does not exist.
                'enabled' => false,
                'configuration' => [],
            ],
        );

        if ($source->enabled) {
            // An operator cannot turn this source into a pull source by
            // accident; there is no connector to pull from.
            $source->forceFill(['enabled' => false])->save();
        }

        return $source;
    }

    private function findAsset(string $hostname): ?Asset
    {
        // Match on the register's own names. A management IP is recorded on a
        // new asset but never used to guess an existing one: an address can be
        // reused, and ADR 0058 rejects an unreviewed IP-to-asset mapping.
        return Asset::query()
            ->where('asset_tag', $hostname)
            ->orWhere('hostname', $hostname)
            ->orWhere('name', $hostname)
            ->first();
    }

    /**
     * Classify a newly proposed device as network equipment when the taxonomy
     * exists. The coverage report uses this slug to skip host-agent gaps.
     */
    private function networkEquipmentTypeId(): ?int
    {
        $id = Taxonomy::query()
            ->where('type', 'asset')
            ->whereIn('slug', ['network-equipment', 'network-device'])
            ->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    private function createAsset(array $device, string $hostname): Asset
    {
        return Asset::query()->create([
            'asset_tag' => $hostname,
            'name' => $hostname,
            'hostname' => $hostname,
            'asset_type_id' => $this->networkEquipmentTypeId(),
            'ip_address' => $this->string(data_get($device, 'identity.managementAddress')),
            'serial_number' => $this->string(data_get($device, 'identity.serial')),
            'manufacturer' => $this->string(data_get($device, 'identity.vendor')),
            'model' => $this->string(data_get($device, 'identity.model')),
            'operating_system' => $this->string(data_get($device, 'identity.os')),
            'os_version' => $this->string(data_get($device, 'identity.osVersion')),
            'notes' => 'Discovered by the network posture collector. Review the owner, type and criticality.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $inventory
     * @param  array<string, mixed>  $device
     * @return array<string, mixed>
     */
    private function payload(array $inventory, array $device): array
    {
        $payload = array_merge($device, [
            'schema' => self::SCHEMA,
            'collector' => $inventory['collector'] ?? null,
        ]);

        return $this->enrichFirmware($payload);
    }

    /**
     * Fill firmware lifecycle facts from the reviewed catalogue. A fact the
     * collector supplied wins; an unknown vendor or series adds nothing and the
     * check stays Unknown.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function enrichFirmware(array $payload): array
    {
        $facts = is_array($payload['facts'] ?? null) ? $payload['facts'] : null;
        $firmware = is_array($facts['firmware'] ?? null) ? $facts['firmware'] : null;

        if ($facts === null || $firmware === null) {
            return $payload;
        }

        $vendor = $this->string(data_get($payload, 'identity.vendor'));
        $version = $this->string($firmware['version'] ?? null);

        if ($vendor === null || $version === null) {
            return $payload;
        }

        $derived = app(FirmwareCatalogue::class)->facts(
            $vendor,
            $version,
            $this->string($firmware['series'] ?? null),
        );

        foreach ($derived as $key => $value) {
            if (! array_key_exists($key, $firmware)) {
                $firmware[$key] = $value;
            }
        }

        $facts['firmware'] = $firmware;
        $payload['facts'] = $facts;

        return $payload;
    }

    private function deviceTime(array $device, CarbonImmutable $fallback): CarbonImmutable
    {
        return $this->date($device['lastSeenAt'] ?? null)
            ?? $this->date(data_get($device, 'config.capturedAt'))
            ?? $fallback;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
