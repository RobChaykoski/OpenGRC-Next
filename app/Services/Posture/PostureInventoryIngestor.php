<?php

namespace App\Services\Posture;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\ModelArtifactFormat;
use App\Enums\ModelArtifactStatus;
use App\Models\Application;
use App\Models\Asset;
use App\Models\EvidenceJob;
use App\Models\EvidenceSource;
use App\Models\ModelArtifact;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ingest one `opengrc.posture/v1` inventory.
 *
 * Discovery proposes; a person approves. Applications are created with the
 * Discovered status and no owner, model artifacts with Proposed/unverified, and
 * both are linked to the asset the inventory names. Re-ingesting updates
 * last-seen timestamps and never overwrites a reviewed name, owner or status.
 */
final class PostureInventoryIngestor
{
    public const EVIDENCE_TYPE = 'posture-inventory';

    public const SOURCE_NAME = 'Posture inventory';

    public function __construct(protected EvidenceIngestor $ingestor) {}

    /**
     * @param  array<string, mixed>  $inventory
     * @return array<string, mixed>
     */
    public function ingest(array $inventory, bool $dryRun = false): array
    {
        $identifier = $this->identifier($inventory);
        $capturedAt = CarbonImmutable::parse((string) ($inventory['capturedAt'] ?? 'now'));
        $hostname = trim((string) data_get($inventory, 'host.hostname', '')) ?: $identifier;

        $work = function () use ($inventory, $identifier, $hostname, $capturedAt, $dryRun): array {
            $asset = $this->findAsset($identifier);
            $assetCreated = $asset === null;

            if ($asset === null && ! $dryRun) {
                $asset = Asset::query()->create([
                    'asset_tag' => $identifier,
                    'name' => $hostname,
                    'hostname' => $hostname,
                    'notes' => 'Discovered by the OpenGRC posture client. Review the owner and criticality.',
                ]);
            }

            $applications = $this->ingestApplications(
                (array) ($inventory['applications'] ?? []),
                $asset,
                $hostname,
                $capturedAt,
                $dryRun,
            );

            $models = $this->ingestModels(
                (array) ($inventory['aiModels'] ?? []),
                $asset,
                $capturedAt,
                $dryRun,
            );

            $recordId = null;

            if (! $dryRun) {
                $recordId = $this->recordEvidence($inventory, $identifier, $capturedAt);
            }

            return [
                'asset' => $identifier,
                'asset_created' => $assetCreated,
                'applications_seen' => $applications['seen'],
                'applications_created' => $applications['created'],
                'applications_updated' => $applications['updated'],
                'models_seen' => $models['seen'],
                'models_created' => $models['created'],
                'models_updated' => $models['updated'],
                'evidence_record_id' => $recordId,
                'dry_run' => $dryRun,
            ];
        };

        return $dryRun ? $work() : DB::transaction($work);
    }

    /**
     * @param  array<string, mixed>  $inventory
     */
    private function identifier(array $inventory): string
    {
        if (($inventory['schema'] ?? null) !== 'opengrc.posture/v1') {
            throw new InvalidArgumentException('Unsupported posture inventory schema.');
        }

        $identifier = trim((string) data_get($inventory, 'asset.identifier', ''));

        if ($identifier === '') {
            throw new InvalidArgumentException('The inventory needs asset.identifier.');
        }

        return $identifier;
    }

    private function findAsset(string $identifier): ?Asset
    {
        return Asset::query()
            ->where('asset_tag', $identifier)
            ->orWhere('hostname', $identifier)
            ->orWhere('name', $identifier)
            ->first();
    }

    /**
     * @param  array<int, mixed>  $candidates
     * @return array{seen: int, created: int, updated: int}
     */
    private function ingestApplications(
        array $candidates,
        ?Asset $asset,
        string $hostname,
        CarbonImmutable $capturedAt,
        bool $dryRun,
    ): array {
        $counts = ['seen' => 0, 'created' => 0, 'updated' => 0];

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $key = trim((string) ($candidate['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $counts['seen']++;

            $existing = Application::query()
                ->where('source', 'posture')
                ->where('external_key', $key)
                ->first();

            if ($existing !== null) {
                $counts['updated']++;

                if (! $dryRun) {
                    $existing->forceFill(['last_seen_at' => $capturedAt])->save();

                    if ($asset !== null) {
                        $existing->assets()->syncWithoutDetaching([
                            $asset->getKey() => ['last_seen_at' => $capturedAt],
                        ]);
                    }
                }

                continue;
            }

            $counts['created']++;

            if ($dryRun) {
                continue;
            }

            $application = Application::query()->create([
                'name' => trim((string) ($candidate['name'] ?? $key)),
                'type' => ApplicationType::SERVER,
                'status' => ApplicationStatus::DISCOVERED,
                'description' => "Discovered on {$hostname} by the OpenGRC posture client.",
                'notes' => $this->applicationNotes($candidate),
                'source' => 'posture',
                'external_key' => $key,
                'discovered_at' => $capturedAt,
                'last_seen_at' => $capturedAt,
            ]);

            if ($asset !== null) {
                $application->assets()->syncWithoutDetaching([
                    $asset->getKey() => [
                        'first_seen_at' => $capturedAt,
                        'last_seen_at' => $capturedAt,
                    ],
                ]);
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function applicationNotes(array $candidate): string
    {
        $parts = [];

        if (isset($candidate['kind'])) {
            $parts[] = 'Kind: '.$candidate['kind'];
        }

        if (isset($candidate['confidence'])) {
            $parts[] = 'Confidence: '.$candidate['confidence'];
        }

        if (isset($candidate['evidence']) && is_array($candidate['evidence'])) {
            $evidence = array_filter(
                $candidate['evidence'],
                fn (mixed $value): bool => is_scalar($value) && $value !== '',
            );

            foreach ($evidence as $name => $value) {
                $parts[] = $name.': '.$value;
            }
        }

        return $parts === [] ? 'Discovered by the posture client.' : implode('; ', $parts);
    }

    /**
     * @param  array<int, mixed>  $candidates
     * @return array{seen: int, created: int, updated: int}
     */
    private function ingestModels(
        array $candidates,
        ?Asset $asset,
        CarbonImmutable $capturedAt,
        bool $dryRun,
    ): array {
        $counts = ['seen' => 0, 'created' => 0, 'updated' => 0];

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $key = trim((string) ($candidate['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $counts['seen']++;

            $existing = $asset === null ? null : ModelArtifact::query()
                ->where('asset_id', $asset->getKey())
                ->where('external_key', $key)
                ->first();

            $digest = trim((string) ($candidate['digest'] ?? ''));
            $revision = $digest !== '' ? $digest : ((string) ($candidate['modifiedAt'] ?? '') ?: null);
            $runtime = trim((string) ($candidate['runtime'] ?? ''));
            $runtimeVersion = trim((string) ($candidate['runtimeVersion'] ?? ''));

            if ($existing !== null) {
                $counts['updated']++;

                if (! $dryRun) {
                    $values = ['last_scanned_at' => $capturedAt];

                    if ($existing->status === ModelArtifactStatus::Proposed) {
                        $values['revision'] = $revision;
                        $values['total_bytes'] = $candidate['sizeBytes'] ?? null;

                        if ($digest !== '') {
                            $values['content_hash'] = $this->hash($digest);
                        }
                    }

                    $existing->forceFill($values)->save();
                }

                continue;
            }

            $counts['created']++;

            if ($dryRun) {
                continue;
            }

            $applicationId = $runtime === ''
                ? null
                : Application::query()
                    ->where('source', 'posture')
                    ->where('external_key', 'app:'.$runtime)
                    ->value('id');

            $rawName = trim((string) ($candidate['name'] ?? $key));

            ModelArtifact::query()->create([
                'name' => ModelArtifact::friendlyName($rawName, $key),
                'external_key' => $key,
                'source' => 'posture',
                'revision' => $revision,
                'format' => $this->format($candidate['format'] ?? null),
                'runtime' => $runtime !== '' ? $runtime : null,
                'runtime_version' => $runtimeVersion !== '' ? $runtimeVersion : null,
                'file_count' => 1,
                'total_bytes' => $candidate['sizeBytes'] ?? null,
                'content_hash' => $digest !== '' ? $this->hash($digest) : null,
                'status' => ModelArtifactStatus::Proposed,
                'provenance_status' => 'unverified',
                'asset_id' => $asset?->getKey(),
                'application_id' => $applicationId,
                'last_scanned_at' => $capturedAt,
                'notes' => 'Discovered by the posture client; review before approval.',
            ]);
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $inventory
     */
    private function recordEvidence(array $inventory, string $identifier, CarbonImmutable $capturedAt): int
    {
        $source = EvidenceSource::query()->firstOrCreate(
            ['name' => self::SOURCE_NAME],
            [
                'type' => EvidenceSourceType::Posture,
                // This is a push source: the inventory arrives through the
                // ingest command, not through the scheduled collector. Keeping
                // it disabled stops evidence:collect from looking for a
                // connector that does not exist and keeps doctor honest.
                'enabled' => false,
                'configuration' => [],
            ],
        );

        if ($source->enabled) {
            $source->forceFill(['enabled' => false])->save();
        }

        $job = EvidenceJob::query()->create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        $job->markRunning();

        $record = $this->ingestor->ingest($source, $job, new NormalisedEvidence(
            externalId: 'posture:'.$identifier,
            evidenceType: self::EVIDENCE_TYPE,
            status: ControlStatus::Unknown,
            collectedAt: $capturedAt,
            payload: $inventory,
            assetIdentifier: $identifier,
        ));

        $job->forceFill([
            'records_seen' => 1,
            'records_created' => $record->wasRecentlyCreated ? 1 : 0,
            'records_duplicate' => $record->wasRecentlyCreated ? 0 : 1,
            'records_failed' => 0,
        ])->save();

        $job->markCompleted();

        $source->recordCollectionSuccess();

        return (int) $record->getKey();
    }

    private function format(mixed $format): ModelArtifactFormat
    {
        return match (strtolower(trim((string) $format))) {
            'gguf' => ModelArtifactFormat::Gguf,
            'safetensors' => ModelArtifactFormat::Safetensors,
            'pt', 'pth', 'ckpt', 'pytorch' => ModelArtifactFormat::Pytorch,
            'onnx' => ModelArtifactFormat::Onnx,
            default => ModelArtifactFormat::Unknown,
        };
    }

    private function hash(string $digest): string
    {
        return str_starts_with($digest, 'sha256:') ? substr($digest, 7) : $digest;
    }
}
