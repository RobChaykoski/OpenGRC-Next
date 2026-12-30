<?php

namespace App\Filament\Exports;

use App\Models\DataAsset;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class DataAssetExporter extends Exporter
{
    protected static ?string $model = DataAsset::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('code')->label('Code'),
            ExportColumn::make('name')->label('Name'),
            ExportColumn::make('scope')
                ->label('Register scope')
                ->state(fn (DataAsset $record): string => match (true) {
                    str_starts_with((string) $record->code, 'OM-') => 'OpenMetadata table',
                    str_starts_with((string) $record->code, 'SQL-') => 'SQL compliance database',
                    default => 'Manual register',
                }),
            ExportColumn::make('description')->label('Description'),
            ExportColumn::make('owner.name')->label('Owner'),
            ExportColumn::make('asset.name')->label('Hosting asset'),
            ExportColumn::make('application.name')->label('Application'),
            ExportColumn::make('classification.label')->label('Classification'),
            ExportColumn::make('classification_status')
                ->label('Classification status')
                ->formatStateUsing(fn (?string $state): string => $state ?? 'unclassified'),
            ExportColumn::make('classification_source')->label('Classification source'),
            ExportColumn::make('classification_reviewed_at')->label('Classification reviewed at'),
            ExportColumn::make('sensitivity')->label('Sensitivity'),
            ExportColumn::make('record_count')->label('Record count'),
            ExportColumn::make('data_types')
                ->label('Data types')
                ->formatStateUsing(fn ($state): string => is_array($state) ? implode(', ', $state) : (string) $state),
            ExportColumn::make('exposure')
                ->label('Exposure')
                ->formatStateUsing(fn ($state): string => $state?->getLabel() ?? ''),
            ExportColumn::make('jurisdictions')
                ->label('Jurisdictions')
                ->formatStateUsing(fn ($state): string => is_array($state) ? implode(', ', $state) : (string) $state),
            ExportColumn::make('regulatory_regimes')
                ->label('Regulatory regimes')
                ->formatStateUsing(fn ($state): string => is_array($state) ? implode(', ', $state) : (string) $state),
            ExportColumn::make('business_criticality')->label('Business criticality'),
            ExportColumn::make('is_active')->label('Active'),
            ExportColumn::make('last_reviewed_at')->label('Last reviewed'),
            ExportColumn::make('created_at')->label('Created at'),
            ExportColumn::make('updated_at')->label('Updated at'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your data asset export has completed and '.number_format($export->successful_rows).' '.str('row')->plural($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.number_format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to export.';
        }

        return $body;
    }

    public function getFileDisk(): string
    {
        return setting('storage.driver', 'private');
    }
}
