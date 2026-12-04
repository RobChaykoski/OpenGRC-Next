<?php

namespace App\Console\Commands;

use App\Models\EvidenceRecord;
use App\Services\Network\FirmwareCatalogue;
use App\Services\Network\NetworkPostureIngestor;
use Illuminate\Console\Command;

/**
 * Compare the latest captured firmware with the reviewed catalogue.
 *
 * This is a reporting command: it does not change a control, a rule or a device.
 * A series missing from the catalogue is Unknown, and the list is the work queue
 * for the next catalogue review.
 */
class CheckNetworkFirmware extends Command
{
    protected $signature = 'opengrc:network:firmware:check
                            {--json : Output machine-readable JSON}';

    protected $description = 'Compare captured network firmware with the reviewed catalogue';

    public function handle(FirmwareCatalogue $catalogue): int
    {
        $records = EvidenceRecord::query()
            ->where('evidence_type', NetworkPostureIngestor::EVIDENCE_TYPE)
            ->orderByDesc('collected_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (EvidenceRecord $record): string => $record->external_id ?: 'record:'.$record->getKey());

        $summary = [
            'catalogue_version' => $catalogue->version(),
            'catalogue_updated_at' => $catalogue->updatedAt(),
            'devices' => 0,
            'current' => 0,
            'outdated' => 0,
            'unsupported' => 0,
            'unknown' => 0,
        ];

        $issues = [];
        $missingSeries = [];

        foreach ($records as $record) {
            $payload = is_array($record->payload) ? $record->payload : [];
            $summary['devices']++;

            $identifier = $this->string(data_get($payload, 'identity.hostname'))
                ?? $this->string($record->external_id)
                ?? 'Device #'.$record->getKey();
            $vendor = strtolower((string) $this->string(data_get($payload, 'identity.vendor')));
            $version = $this->string(data_get($payload, 'facts.firmware.version'));
            $series = $this->string(data_get($payload, 'facts.firmware.series'));

            if ($version === null) {
                $summary['unknown']++;

                continue;
            }

            $entry = $vendor !== '' ? $catalogue->entry($vendor, $version, $series) : null;
            $derived = $vendor !== '' ? $catalogue->facts($vendor, $version, $series) : [];

            $current = $this->boolOrNull(data_get($payload, 'facts.firmware.current'))
                ?? $this->boolOrNull($derived['current'] ?? null);
            $endOfSupport = $this->boolOrNull(data_get($payload, 'facts.firmware.endOfSupport'))
                ?? $this->boolOrNull($derived['endOfSupport'] ?? null);
            $latest = $this->string(data_get($payload, 'facts.firmware.latestVersion'))
                ?? $this->string($derived['latestVersion'] ?? null);

            if ($current === null && $endOfSupport === null) {
                $summary['unknown']++;
                $vendorLabel = $vendor !== '' ? $vendor : 'unknown vendor';
                $missingSeries[$vendorLabel.' '.($series ?? $catalogue->series($version) ?? '?')] = true;
                $issues[] = $this->issue($identifier, $vendor, $version, $series, 'unknown', $latest);

                continue;
            }

            $state = match (true) {
                $endOfSupport === true => 'unsupported',
                $current === false => 'outdated',
                default => 'current',
            };

            $summary[$state]++;

            if ($state !== 'current') {
                $issues[] = $this->issue($identifier, $vendor, $version, $series, $state, $latest);
            }
        }

        $summary['missing_series'] = array_keys($missingSeries);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'generated_at' => now()->toIso8601String(),
                'summary' => $summary,
                'issues' => $issues,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Field', 'Value'],
            [
                ['Catalogue', 'v'.$summary['catalogue_version'].($summary['catalogue_updated_at'] !== null ? ' updated '.$summary['catalogue_updated_at'] : ' (no review date)')],
                ['Devices', $summary['devices']],
                ['Current', $summary['current']],
                ['Outdated', $summary['outdated']],
                ['Unsupported', $summary['unsupported']],
                ['Unknown', $summary['unknown']],
            ]
        );

        if ($summary['devices'] === 0) {
            $this->info('No network posture captures yet.');

            return self::SUCCESS;
        }

        if ($issues !== []) {
            $this->table(
                ['Device', 'Vendor', 'Version', 'Series', 'State', 'Latest'],
                array_map(fn (array $issue): array => [
                    $issue['device'],
                    $issue['vendor'] ?: '-',
                    $issue['version'] ?? '-',
                    $issue['series'] ?? '-',
                    $issue['state'],
                    $issue['latest'] ?? '-',
                ], $issues)
            );
        } else {
            $this->info('Every captured device is current against the catalogue.');
        }

        if ($summary['missing_series'] !== []) {
            $this->warn(
                'Series missing from the catalogue: '.implode(', ', $summary['missing_series'])
                .'. Add them before treating those devices as covered.'
            );
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function issue(
        string $device,
        string $vendor,
        string $version,
        ?string $series,
        string $state,
        ?string $latest,
    ): array {
        return [
            'device' => $device,
            'vendor' => $vendor,
            'version' => $version,
            'series' => $series,
            'state' => $state,
            'latest' => $latest,
        ];
    }

    private function boolOrNull(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
