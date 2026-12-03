<?php

namespace App\Services\Posture;

use App\Enums\ApplicationStatus;
use App\Enums\ModelArtifactStatus;
use App\Models\Application;
use App\Models\EvidenceRecord;
use App\Models\ModelArtifact;
use Carbon\CarbonImmutable;

/**
 * Derived coverage and freshness for the host posture inventory.
 *
 * This is not a health score. It counts hosts that reported, hosts that stopped
 * reporting, collectors that could not be read, and registers that nobody has
 * reviewed. A host with no inventory is Unknown, not a clean zero.
 */
final class PostureCoverageReport
{
    /**
     * The client runs daily. Two missed runs make a host stale rather than
     * current; the number is a freshness boundary, not a compliance threshold.
     */
    public const FRESH_FOR_HOURS = 48;

    /**
     * One row per host that has ever reported an inventory, latest capture only.
     *
     * @return list<array{
     *     identifier: string,
     *     assetId: int|null,
     *     capturedAt: CarbonImmutable|null,
     *     fresh: bool|null,
     *     collectorsKnown: bool,
     *     collectors: array<string, array{status: string|null, reason: string|null}>,
     *     unreadable: list<string>,
     *     applicationsTotal: int|null,
     *     applicationsDiscovered: int|null,
     *     modelsTotal: int|null,
     *     modelsProposed: int|null
     * }>
     */
    public function hosts(): array
    {
        $latestPerHost = EvidenceRecord::query()
            ->select(['id', 'asset_id', 'external_id', 'collected_at', 'payload'])
            ->where('evidence_type', PostureInventoryIngestor::EVIDENCE_TYPE)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (EvidenceRecord $record): string => $record->asset_id !== null
                ? 'asset:'.$record->asset_id
                : 'external:'.$record->external_id);

        $assetIds = $latestPerHost
            ->pluck('asset_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        [$applications, $models] = $this->registerCounts($assetIds);
        $cutoff = CarbonImmutable::now()->subHours(self::FRESH_FOR_HOURS);

        return $latestPerHost->map(function (EvidenceRecord $record) use ($applications, $models, $cutoff): array {
            $capturedAt = $record->collected_at !== null
                ? CarbonImmutable::instance($record->collected_at)
                : null;

            $collection = $record->payload['collection'] ?? null;
            $collectors = [];
            $unreadable = [];

            if (is_array($collection)) {
                foreach ($collection as $name => $status) {
                    $state = is_array($status) ? ($status['status'] ?? null) : null;
                    $reason = is_array($status) ? ($status['reason'] ?? null) : null;

                    $collectors[(string) $name] = [
                        'status' => is_string($state) ? $state : null,
                        'reason' => is_string($reason) ? $reason : null,
                    ];

                    if ($state !== 'ok') {
                        $unreadable[] = (string) $name;
                    }
                }
            }

            $assetId = $record->asset_id;

            return [
                'identifier' => (string) ($record->payload['asset']['identifier'] ?? $record->external_id),
                'assetId' => $assetId,
                'capturedAt' => $capturedAt,
                'fresh' => $capturedAt !== null ? $capturedAt->gte($cutoff) : null,
                'collectorsKnown' => is_array($collection),
                'collectors' => $collectors,
                'unreadable' => $unreadable,
                'applicationsTotal' => $assetId !== null ? ($applications[$assetId]['total'] ?? 0) : null,
                'applicationsDiscovered' => $assetId !== null ? ($applications[$assetId]['discovered'] ?? 0) : null,
                'modelsTotal' => $assetId !== null ? ($models[$assetId]['total'] ?? 0) : null,
                'modelsProposed' => $assetId !== null ? ($models[$assetId]['proposed'] ?? 0) : null,
            ];
        })->values()->all();
    }

    /**
     * @param  list<int>  $assetIds
     * @return array{0: array<int, array{total: int, discovered: int}>, 1: array<int, array{total: int, proposed: int}>}
     */
    private function registerCounts(array $assetIds): array
    {
        if ($assetIds === []) {
            return [[], []];
        }

        $applications = [];
        $rows = Application::query()
            ->whereHas('assets', fn ($query) => $query->whereIn('assets.id', $assetIds))
            ->with(['assets' => fn ($query) => $query->whereIn('assets.id', $assetIds)])
            ->get();

        foreach ($rows as $application) {
            foreach ($application->assets as $asset) {
                $applications[$asset->getKey()] ??= ['total' => 0, 'discovered' => 0];
                $applications[$asset->getKey()]['total']++;

                if ($application->status === ApplicationStatus::DISCOVERED) {
                    $applications[$asset->getKey()]['discovered']++;
                }
            }
        }

        $models = [];

        foreach (ModelArtifact::query()->whereIn('asset_id', $assetIds)->get() as $model) {
            $assetId = (int) $model->asset_id;
            $models[$assetId] ??= ['total' => 0, 'proposed' => 0];
            $models[$assetId]['total']++;

            if ($model->status === ModelArtifactStatus::Proposed) {
                $models[$assetId]['proposed']++;
            }
        }

        return [$applications, $models];
    }

    /**
     * @return array{
     *     hostsKnown: int,
     *     hostsFresh: int,
     *     hostsStale: int,
     *     latestCapturedAt: CarbonImmutable|null,
     *     collectorsUnreadable: int,
     *     unreadableByName: array<string, int>,
     *     recordsWithoutCollection: int,
     *     unreviewedApplications: int,
     *     unreviewedModels: int
     * }
     */
    public function summary(): array
    {
        $hosts = $this->hosts();
        $hostsFresh = 0;
        $unreadableByName = [];
        $recordsWithoutCollection = 0;
        $latestCapturedAt = null;

        foreach ($hosts as $host) {
            if ($host['fresh'] === true) {
                $hostsFresh++;
            }

            if ($host['capturedAt'] !== null
                && ($latestCapturedAt === null || $host['capturedAt']->gt($latestCapturedAt))) {
                $latestCapturedAt = $host['capturedAt'];
            }

            if (! $host['collectorsKnown']) {
                $recordsWithoutCollection++;
            }

            foreach ($host['unreadable'] as $name) {
                $unreadableByName[$name] = ($unreadableByName[$name] ?? 0) + 1;
            }
        }

        $hostsKnown = count($hosts);

        return [
            'hostsKnown' => $hostsKnown,
            'hostsFresh' => $hostsFresh,
            'hostsStale' => $hostsKnown - $hostsFresh,
            'latestCapturedAt' => $latestCapturedAt,
            'collectorsUnreadable' => array_sum($unreadableByName),
            'unreadableByName' => $unreadableByName,
            'recordsWithoutCollection' => $recordsWithoutCollection,
            'unreviewedApplications' => Application::query()
                ->where('status', ApplicationStatus::DISCOVERED)
                ->count(),
            'unreviewedModels' => ModelArtifact::query()
                ->where('status', ModelArtifactStatus::Proposed)
                ->count(),
        ];
    }
}
