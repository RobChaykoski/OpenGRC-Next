<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ApplicationResource;
use App\Filament\Resources\AssetResource;
use App\Filament\Resources\EvidenceRecordResource;
use App\Filament\Resources\ModelArtifactResource;
use App\Services\Posture\PostureCoverageReport;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Host posture at a glance: who reported, what could not be read, and what
 * nobody has reviewed.
 *
 * The widget never renders a percentage. An unreachable collector or a host
 * that stopped reporting is Unknown, not a clean zero.
 */
class HostPostureWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 2;

    protected function getStats(): array
    {
        $summary = app(PostureCoverageReport::class)->summary();

        $hostsKnown = $summary['hostsKnown'];
        $hostsStale = $summary['hostsStale'];
        $latest = $summary['latestCapturedAt'];
        $unreadable = $summary['collectorsUnreadable'];
        $withoutCollection = $summary['recordsWithoutCollection'];

        $hostsColor = match (true) {
            $hostsKnown === 0 => 'gray',
            $hostsStale > 0 => 'warning',
            default => 'success',
        };

        $freshnessColor = match (true) {
            $latest === null => 'gray',
            $latest->gte(now()->subHours(PostureCoverageReport::FRESH_FOR_HOURS)) => 'success',
            default => 'warning',
        };

        $collectorColor = match (true) {
            $hostsKnown === 0 => 'gray',
            $unreadable > 0, $withoutCollection > 0 => 'warning',
            default => 'success',
        };

        $reviewColor = match (true) {
            $hostsKnown === 0 => 'gray',
            $summary['unreviewedApplications'] > 0 => 'warning',
            default => 'success',
        };

        $modelColor = match (true) {
            $hostsKnown === 0 => 'gray',
            $summary['unreviewedModels'] > 0 => 'warning',
            default => 'success',
        };

        return [
            Stat::make(
                __('dspm.host_posture.freshness'),
                $latest?->diffForHumans() ?? __('dspm.host_posture.never'),
            )
                ->description($latest === null
                    ? __('dspm.host_posture.not_ingested')
                    : __('dspm.host_posture.last_captured', ['date' => $latest->toDayDateTimeString()]))
                ->descriptionIcon('heroicon-m-clock')
                ->color($freshnessColor)
                ->url(EvidenceRecordResource::getUrl()),

            Stat::make(
                __('dspm.host_posture.hosts'),
                $hostsKnown === 0
                    ? '—'
                    : $summary['hostsFresh'].' / '.$hostsKnown,
            )
                ->description(match (true) {
                    $hostsKnown === 0 => __('dspm.host_posture.not_ingested'),
                    $hostsStale > 0 => __('dspm.host_posture.hosts_stale', ['count' => $hostsStale]),
                    default => __('dspm.host_posture.hosts_fresh', ['hours' => PostureCoverageReport::FRESH_FOR_HOURS]),
                })
                ->descriptionIcon('heroicon-m-server-stack')
                ->color($hostsColor)
                ->url(AssetResource::getUrl()),

            Stat::make(
                __('dspm.host_posture.unreadable'),
                match (true) {
                    $hostsKnown === 0 => '—',
                    $withoutCollection > 0 && $unreadable === 0 => __('dspm.host_posture.unknown'),
                    default => $unreadable,
                },
            )
                ->description($this->collectorDescription($summary))
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($collectorColor)
                ->url(EvidenceRecordResource::getUrl()),

            Stat::make(
                __('dspm.host_posture.applications'),
                $hostsKnown === 0 ? '—' : $summary['unreviewedApplications'],
            )
                ->description($hostsKnown === 0
                    ? __('dspm.host_posture.not_ingested')
                    : __('dspm.host_posture.applications_detail'))
                ->descriptionIcon('heroicon-m-clipboard-document-check')
                ->color($reviewColor)
                ->url(ApplicationResource::getUrl()),

            Stat::make(
                __('dspm.host_posture.models'),
                $hostsKnown === 0 ? '—' : $summary['unreviewedModels'],
            )
                ->description($hostsKnown === 0
                    ? __('dspm.host_posture.not_ingested')
                    : __('dspm.host_posture.models_detail'))
                ->descriptionIcon('heroicon-m-cube')
                ->color($modelColor)
                ->url(ModelArtifactResource::getUrl()),
        ];
    }

    /**
     * @param  array{unreadableByName: array<string, int>, recordsWithoutCollection: int, collectorsUnreadable: int, hostsKnown: int}  $summary
     */
    private function collectorDescription(array $summary): string
    {
        if ($summary['hostsKnown'] === 0) {
            return __('dspm.host_posture.not_ingested');
        }

        $parts = [];

        if ($summary['unreadableByName'] !== []) {
            $names = collect($summary['unreadableByName'])
                ->map(fn (int $count, string $name): string => $name.' ('.$count.')')
                ->implode(', ');

            $parts[] = __('dspm.host_posture.unreadable_detail', ['names' => $names]);
        }

        if ($summary['recordsWithoutCollection'] > 0) {
            $parts[] = __('dspm.host_posture.without_collection', ['count' => $summary['recordsWithoutCollection']]);
        }

        if ($parts === []) {
            return __('dspm.host_posture.all_readable');
        }

        return implode(' · ', $parts);
    }
}
