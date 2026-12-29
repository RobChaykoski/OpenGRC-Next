<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\SqlCompliance;
use App\Services\Data\SqlComplianceReview;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * SQL compliance review status from OpenMetadata database evidence.
 *
 * Aggregate only: database counts and review state, never rows or credentials.
 */
class SqlComplianceWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 9;

    protected function getStats(): array
    {
        $result = app(SqlComplianceReview::class)->overview();
        $summary = $result['summary'];

        if (($summary['databases'] ?? 0) === 0) {
            return [
                Stat::make(__('dspm.sql.heading'), '—')
                    ->description(__('dspm.sql.not_configured'))
                    ->descriptionIcon('heroicon-m-table-cells')
                    ->color('gray')
                    ->url(SqlCompliance::getUrl()),
            ];
        }

        $classified = $summary['classified_percent'] ?? null;
        $coverageColor = match (true) {
            $classified === null => 'gray',
            $classified >= 90 => 'success',
            $classified >= 50 => 'warning',
            default => 'danger',
        };

        return [
            Stat::make(__('dspm.sql.databases'), $summary['databases'])
                ->description(__('dspm.sql.databases_detail', [
                    'pending' => $summary['pending'] ?? 0,
                    'accepted' => $summary['accepted'] ?? 0,
                ]))
                ->descriptionIcon('heroicon-m-table-cells')
                ->color(($summary['pending'] ?? 0) > 0 ? 'warning' : 'success')
                ->url(SqlCompliance::getUrl()),

            Stat::make(__('dspm.sql.pending'), $summary['pending'] ?? 0)
                ->description(__('dspm.sql.pending_detail', [
                    'stale' => $summary['stale'] ?? 0,
                    'dismissed' => $summary['dismissed'] ?? 0,
                ]))
                ->descriptionIcon('heroicon-m-clipboard-document-check')
                ->color(($summary['pending'] ?? 0) > 0 ? 'warning' : 'success')
                ->url(SqlCompliance::getUrl()),

            Stat::make(__('dspm.sql.accepted'), $summary['accepted'] ?? 0)
                ->description(__('dspm.sql.accepted_detail'))
                ->descriptionIcon('heroicon-m-check-badge')
                ->color('success')
                ->url(SqlCompliance::getUrl()),

            Stat::make(
                __('dspm.sql.classification'),
                $classified === null ? '—' : $classified.'%',
            )
                ->description(__('dspm.sql.classification_detail', [
                    'classified' => number_format($summary['classified'] ?? 0),
                    'total' => number_format($summary['tables'] ?? 0),
                    'sensitive' => number_format($summary['sensitive'] ?? 0),
                ]))
                ->descriptionIcon('heroicon-m-tag')
                ->color($coverageColor)
                ->url(SqlCompliance::getUrl()),
        ];
    }
}
