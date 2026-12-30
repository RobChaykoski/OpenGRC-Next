<?php

namespace App\Filament\Resources;

use App\Enums\DataExposure;
use App\Filament\Exports\DataAssetExporter;
use App\Filament\Resources\DataAssetResource\Pages\CreateDataAsset;
use App\Filament\Resources\DataAssetResource\Pages\EditDataAsset;
use App\Filament\Resources\DataAssetResource\Pages\ListDataAssets;
use App\Filament\Resources\DataAssetResource\Pages\ViewDataAsset;
use App\Models\DataAsset;
use App\Models\User;
use App\Services\Data\DataAssetRisk;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The dataset register behind the data map and the risk-first dashboard.
 *
 * The register records what a person asserts; the score and control coverage
 * are derived and shown with their missing factors, never filled in.
 */
class DataAssetResource extends Resource
{
    protected static ?string $model = DataAsset::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-circle-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'Registers';

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return __('data_asset.navigation.label');
    }

    public static function getModelLabel(): string
    {
        return __('data_asset.model.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('data_asset.model.plural_label');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('data_asset.sections.identity'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label(__('data_asset.fields.code'))
                            ->helperText(__('data_asset.helpers.code'))
                            ->required()
                            ->maxLength(32)
                            ->unique(ignoreRecord: true),

                        TextInput::make('name')
                            ->label(__('data_asset.fields.name'))
                            ->required()
                            ->maxLength(255),

                        Textarea::make('description')
                            ->label(__('data_asset.fields.description'))
                            ->maxLength(65535)
                            ->columnSpanFull(),

                        Select::make('owner_id')
                            ->label(__('data_asset.fields.owner'))
                            ->relationship('owner', 'name')
                            ->searchable()
                            ->preload(),

                        DatePicker::make('last_reviewed_at')
                            ->label(__('data_asset.fields.last_reviewed_at')),

                        Toggle::make('is_active')
                            ->label(__('data_asset.fields.is_active'))
                            ->default(true),
                    ]),

                Section::make(__('data_asset.sections.classification'))
                    ->columns(2)
                    ->schema([
                        Select::make('classification_id')
                            ->label(__('data_asset.fields.classification'))
                            ->relationship('classification', 'label')
                            ->searchable()
                            ->preload(),

                        TextInput::make('classification_source')
                            ->label(__('data_asset.fields.classification_source'))
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder(__('data_asset.classification_status.unclassified')),

                        Select::make('classification_status')
                            ->label(__('data_asset.fields.classification_status'))
                            ->options(__('data_asset.classification_status'))
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder(__('data_asset.classification_status.unclassified')),

                        Select::make('sensitivity')
                            ->label(__('data_asset.fields.sensitivity'))
                            ->helperText(__('data_asset.helpers.sensitivity'))
                            ->options(__('data_asset.sensitivity'))
                            ->required(),

                        TextInput::make('record_count')
                            ->label(__('data_asset.fields.record_count'))
                            ->helperText(__('data_asset.helpers.record_count'))
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(9_007_199_254_740_991),

                        Select::make('exposure')
                            ->label(__('data_asset.fields.exposure'))
                            ->helperText(__('data_asset.helpers.exposure'))
                            ->options(collect(DataExposure::cases())->mapWithKeys(
                                fn (DataExposure $case): array => [$case->value => $case->getLabel()],
                            ))
                            ->default(DataExposure::UNKNOWN->value)
                            ->required(),

                        Select::make('business_criticality')
                            ->label(__('data_asset.fields.business_criticality'))
                            ->helperText(__('data_asset.helpers.business_criticality'))
                            ->options(__('data_asset.criticality'))
                            ->required(),

                        Select::make('data_types')
                            ->label(__('data_asset.fields.data_types'))
                            ->options(__('data_asset.data_types'))
                            ->multiple()
                            ->searchable(),

                        Select::make('regulatory_regimes')
                            ->label(__('data_asset.fields.regulatory_regimes'))
                            ->helperText(__('data_asset.helpers.regulatory_regimes'))
                            ->options(__('data_asset.regimes'))
                            ->multiple()
                            ->searchable(),

                        TagsInput::make('jurisdictions')
                            ->label(__('data_asset.fields.jurisdictions'))
                            ->placeholder('CA, US, EU')
                            ->columnSpanFull(),
                    ]),

                Section::make(__('data_asset.sections.relationships'))
                    ->columns(2)
                    ->schema([
                        Select::make('asset_id')
                            ->label(__('data_asset.fields.asset'))
                            ->relationship('asset', 'name')
                            ->searchable()
                            ->preload(),

                        Select::make('application_id')
                            ->label(__('data_asset.fields.application'))
                            ->relationship('application', 'name')
                            ->searchable()
                            ->preload(),

                        Select::make('vendors')
                            ->label(__('data_asset.fields.vendors'))
                            ->helperText(__('data_asset.helpers.vendors'))
                            ->relationship('vendors', 'name')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),

                        Select::make('implementations')
                            ->label(__('data_asset.fields.implementations'))
                            ->helperText(__('data_asset.helpers.implementations'))
                            ->relationship('implementations', 'title')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),

                        Select::make('risks')
                            ->label(__('data_asset.fields.risks'))
                            ->relationship('risks', 'name')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('data_asset.sections.risk'))
                    ->columns(3)
                    ->schema([
                        TextEntry::make('risk_index')
                            ->label(__('data_asset.risk.index'))
                            ->state(fn (DataAsset $record): string|int => self::risk($record)['index'] ?? __('data_asset.risk.unknown')),

                        TextEntry::make('risk_band')
                            ->label(__('data_asset.risk.band'))
                            ->badge()
                            ->state(fn (DataAsset $record): string => __('data_asset.risk.bands.'.self::risk($record)['band']))
                            ->color(fn (DataAsset $record): string => self::bandColor(self::risk($record)['band'])),

                        TextEntry::make('risk_controls')
                            ->label(__('data_asset.risk.controls'))
                            ->state(fn (DataAsset $record): string => self::controlSummary(self::risk($record))),

                        TextEntry::make('risk_missing')
                            ->label(__('data_asset.risk.missing_label'))
                            ->state(fn (DataAsset $record): ?string => self::missingSummary(self::risk($record)))
                            ->visible(fn (DataAsset $record): bool => self::risk($record)['missing'] !== [])
                            ->columnSpanFull(),

                        KeyValueEntry::make('risk_factors')
                            ->label(__('data_asset.risk.index'))
                            ->state(fn (DataAsset $record): array => self::factorSummary(self::risk($record)))
                            ->columnSpanFull(),

                        TextEntry::make('risk_explanation')
                            ->state(__('data_asset.risk.explanation'))
                            ->columnSpanFull(),
                    ]),

                Section::make(__('data_asset.sections.identity'))
                    ->columns(2)
                    ->schema([
                        TextEntry::make('code')->label(__('data_asset.fields.code')),
                        TextEntry::make('name')->label(__('data_asset.fields.name')),
                        TextEntry::make('description')
                            ->label(__('data_asset.fields.description'))
                            ->columnSpanFull(),
                        TextEntry::make('owner.name')->label(__('data_asset.fields.owner')),
                        TextEntry::make('last_reviewed_at')
                            ->label(__('data_asset.fields.last_reviewed_at'))
                            ->date(),
                        TextEntry::make('is_active')
                            ->label(__('data_asset.fields.is_active'))
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? __('data_asset.active') : __('data_asset.inactive'))
                            ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                    ]),

                Section::make(__('data_asset.sections.classification'))
                    ->columns(3)
                    ->schema([
                        TextEntry::make('classification.label')->label(__('data_asset.fields.classification')),
                        TextEntry::make('classification_status')
                            ->label(__('data_asset.fields.classification_status'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state !== null
                                ? (__('data_asset.classification_status.'.$state) ?: $state)
                                : __('data_asset.classification_status.unclassified'))
                            ->color(fn (?string $state): string => match ($state) {
                                DataAsset::CLASSIFICATION_CONFIRMED => 'success',
                                DataAsset::CLASSIFICATION_SUGGESTED => 'warning',
                                default => 'gray',
                            }),
                        TextEntry::make('classification_source')
                            ->label(__('data_asset.fields.classification_source'))
                            ->placeholder('—'),
                        TextEntry::make('classification_reviewed_at')
                            ->label(__('data_asset.fields.classification_reviewed_at'))
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('classificationReviewer.name')
                            ->label(__('data_asset.fields.classification_reviewer'))
                            ->placeholder('—'),
                        TextEntry::make('sensitivity')
                            ->label(__('data_asset.fields.sensitivity'))
                            ->state(fn (DataAsset $record): string => $record->sensitivity === null
                                ? __('data_asset.risk.unknown')
                                : __('data_asset.sensitivity.'.$record->sensitivity)),
                        TextEntry::make('record_count')
                            ->label(__('data_asset.fields.record_count'))
                            ->numeric()
                            ->placeholder('—'),
                        TextEntry::make('data_types')
                            ->label(__('data_asset.fields.data_types'))
                            ->state(fn (DataAsset $record): string => collect($record->data_types ?? [])
                                ->map(fn (string $type): string => __('data_asset.data_types.'.$type))
                                ->join(', ') ?: '—'),
                        TextEntry::make('exposure')
                            ->label(__('data_asset.fields.exposure'))
                            ->badge()
                            ->color(fn (DataExposure $state): string => $state->getColor()),
                        TextEntry::make('business_criticality')
                            ->label(__('data_asset.fields.business_criticality'))
                            ->state(fn (DataAsset $record): string => $record->business_criticality === null
                                ? __('data_asset.risk.unknown')
                                : __('data_asset.criticality.'.$record->business_criticality)),
                        TextEntry::make('jurisdictions')
                            ->label(__('data_asset.fields.jurisdictions'))
                            ->state(fn (DataAsset $record): string => collect($record->jurisdictions ?? [])->join(', ') ?: '—'),
                        TextEntry::make('regulatory_regimes')
                            ->label(__('data_asset.fields.regulatory_regimes'))
                            ->state(fn (DataAsset $record): string => collect($record->regulatory_regimes ?? [])
                                ->map(fn (string $regime): string => __('data_asset.regimes.'.$regime))
                                ->join(', ') ?: '—'),
                    ]),

                Section::make(__('data_asset.sections.relationships'))
                    ->columns(2)
                    ->schema([
                        TextEntry::make('asset.name')->label(__('data_asset.fields.asset'))->placeholder('—'),
                        TextEntry::make('application.name')->label(__('data_asset.fields.application'))->placeholder('—'),
                        TextEntry::make('vendors')
                            ->label(__('data_asset.fields.vendors'))
                            ->state(fn (DataAsset $record): string => $record->vendors->pluck('name')->join(', ') ?: '—'),
                        TextEntry::make('implementations')
                            ->label(__('data_asset.fields.implementations'))
                            ->state(fn (DataAsset $record): string => $record->implementations->pluck('title')->join(', ') ?: '—'),
                        TextEntry::make('risks')
                            ->label(__('data_asset.fields.risks'))
                            ->state(fn (DataAsset $record): string => $record->risks->pluck('name')->join(', ') ?: '—')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label(__('data_asset.table.code'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('scope')
                    ->label(__('data_asset.table.scope'))
                    ->badge()
                    ->state(fn (DataAsset $record): string => self::scopeLabel($record))
                    ->color(fn (DataAsset $record): string => self::scopeColor($record))
                    ->searchable(false)
                    ->sortable(false),

                TextColumn::make('name')
                    ->label(__('data_asset.table.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('owner.name')
                    ->label(__('data_asset.table.owner'))
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('classification.label')
                    ->label(__('data_asset.table.classification'))
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('classification_status')
                    ->label(__('data_asset.table.classification_status'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state !== null
                        ? (__('data_asset.classification_status.'.$state) ?: $state)
                        : __('data_asset.classification_status.unclassified'))
                    ->color(fn (?string $state): string => match ($state) {
                        DataAsset::CLASSIFICATION_CONFIRMED => 'success',
                        DataAsset::CLASSIFICATION_SUGGESTED => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('record_count')
                    ->label(__('data_asset.table.records'))
                    ->numeric()
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('exposure')
                    ->label(__('data_asset.table.exposure'))
                    ->badge()
                    ->color(fn (DataExposure $state): string => $state->getColor())
                    ->sortable(),

                TextColumn::make('risk')
                    ->label(__('data_asset.table.risk'))
                    ->state(fn (DataAsset $record): string => self::riskLabel($record))
                    ->badge()
                    ->color(fn (DataAsset $record): string => self::bandColor(self::risk($record)['band']))
                    ->sortable(false)
                    ->searchable(false),

                TextColumn::make('updated_at')
                    ->label(__('data_asset.table.updated'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('owner_id')
                    ->label(__('data_asset.fields.owner'))
                    ->relationship('owner', 'name')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('classification_id')
                    ->label(__('data_asset.fields.classification'))
                    ->relationship('classification', 'label')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('classification_status')
                    ->label(__('data_asset.fields.classification_status'))
                    ->options([
                        DataAsset::CLASSIFICATION_SUGGESTED => __('data_asset.classification_status.suggested'),
                        DataAsset::CLASSIFICATION_CONFIRMED => __('data_asset.classification_status.confirmed'),
                    ]),

                SelectFilter::make('exposure')
                    ->label(__('data_asset.fields.exposure'))
                    ->options(collect(DataExposure::cases())->mapWithKeys(
                        fn (DataExposure $case): array => [$case->value => $case->getLabel()],
                    )),

                Filter::make('scope')
                    ->label(__('data_asset.filters.scope'))
                    ->form([
                        Select::make('kind')
                            ->label(__('data_asset.filters.scope'))
                            ->options([
                                'catalog' => __('data_asset.scope.catalog'),
                                'sql' => __('data_asset.scope.sql'),
                                'manual' => __('data_asset.scope.manual'),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['kind'] ?? null) {
                            'catalog' => $query->where('code', 'like', 'OM-%'),
                            'sql' => $query->where('code', 'like', 'SQL-%'),
                            'manual' => $query->where('code', 'not like', 'OM-%')->where('code', 'not like', 'SQL-%'),
                            default => $query,
                        };
                    }),

                Filter::make('unowned')
                    ->label(__('data_asset.filters.unowned'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('owner_id')),

                Filter::make('unclassified')
                    ->label(__('data_asset.filters.unclassified'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('classification_id')),

                Filter::make('missing_criticality')
                    ->label(__('data_asset.filters.missing_criticality'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('business_criticality')),

                TernaryFilter::make('is_active')
                    ->label(__('data_asset.fields.is_active')),
            ])
            ->headerActions([
                ExportAction::make()
                    ->exporter(DataAssetExporter::class)
                    ->icon('heroicon-o-arrow-down-tray'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('confirmClassification')
                    ->label(__('data_asset.actions.confirm_classification'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (DataAsset $record): bool => $record->classification_id !== null
                        && $record->classification_status !== DataAsset::CLASSIFICATION_CONFIRMED)
                    ->authorize(fn (): bool => auth()->user()?->can('create', DataAsset::class) ?? false)
                    ->action(function (DataAsset $record): void {
                        $user = auth()->user();

                        if ($user instanceof User) {
                            $record->confirmClassification($user);
                        }
                    }),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('assignOwner')
                        ->label(__('data_asset.actions.assign_owner'))
                        ->icon('heroicon-o-user')
                        ->authorize(fn (): bool => auth()->user()?->can('create', DataAsset::class) ?? false)
                        ->form([
                            Select::make('owner_id')
                                ->label(__('data_asset.fields.owner'))
                                ->relationship('owner', 'name')
                                ->searchable()
                                ->preload()
                                ->required(),
                        ])
                        ->action(function ($records, array $data): void {
                            $records->each->update(['owner_id' => $data['owner_id']]);
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('assignClassification')
                        ->label(__('data_asset.actions.assign_classification'))
                        ->icon('heroicon-o-tag')
                        ->authorize(fn (): bool => auth()->user()?->can('create', DataAsset::class) ?? false)
                        ->form([
                            Select::make('classification_id')
                                ->label(__('data_asset.fields.classification'))
                                ->relationship('classification', 'label')
                                ->searchable()
                                ->preload()
                                ->required(),
                        ])
                        ->action(function ($records, array $data): void {
                            $user = auth()->user();

                            if ($user instanceof User) {
                                $records->each(function (DataAsset $record) use ($data, $user): void {
                                    $record->forceFill([
                                        'classification_id' => $data['classification_id'],
                                        'classification_source' => 'manual',
                                        'classification_status' => DataAsset::CLASSIFICATION_CONFIRMED,
                                        'classification_reviewed_at' => now(),
                                        'classification_reviewed_by' => $user->getKey(),
                                        'last_reviewed_at' => today(),
                                    ])->save();
                                });
                            }
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('confirmClassification')
                        ->label(__('data_asset.actions.confirm_classification'))
                        ->icon('heroicon-o-check-badge')
                        ->color('success')
                        ->requiresConfirmation()
                        ->authorize(fn (): bool => auth()->user()?->can('create', DataAsset::class) ?? false)
                        ->action(function ($records): void {
                            $user = auth()->user();

                            if ($user instanceof User) {
                                $records->each(fn (DataAsset $record) => $record->confirmClassification($user));
                            }
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('setBusinessCriticality')
                        ->label(__('data_asset.actions.set_criticality'))
                        ->icon('heroicon-o-fire')
                        ->authorize(fn (): bool => auth()->user()?->can('create', DataAsset::class) ?? false)
                        ->form([
                            Select::make('business_criticality')
                                ->label(__('data_asset.fields.business_criticality'))
                                ->options(__('data_asset.criticality'))
                                ->required(),
                        ])
                        ->action(function ($records, array $data): void {
                            $records->each->update(['business_criticality' => $data['business_criticality']]);
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('setExposure')
                        ->label(__('data_asset.actions.set_exposure'))
                        ->icon('heroicon-o-eye')
                        ->authorize(fn (): bool => auth()->user()?->can('create', DataAsset::class) ?? false)
                        ->form([
                            Select::make('exposure')
                                ->label(__('data_asset.fields.exposure'))
                                ->options(collect(DataExposure::cases())->mapWithKeys(
                                    fn (DataExposure $case): array => [$case->value => $case->getLabel()],
                                ))
                                ->required(),
                        ])
                        ->action(function ($records, array $data): void {
                            $records->each->update(['exposure' => $data['exposure']]);
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('setRegulatoryRegimes')
                        ->label(__('data_asset.actions.set_regimes'))
                        ->icon('heroicon-o-scale')
                        ->authorize(fn (): bool => auth()->user()?->can('create', DataAsset::class) ?? false)
                        ->form([
                            Select::make('regulatory_regimes')
                                ->label(__('data_asset.fields.regulatory_regimes'))
                                ->options(__('data_asset.regimes'))
                                ->multiple()
                                ->required(),
                        ])
                        ->action(function ($records, array $data): void {
                            $records->each->update(['regulatory_regimes' => $data['regulatory_regimes']]);
                        })
                        ->deselectRecordsAfterCompletion(),

                    ExportBulkAction::make()
                        ->exporter(DataAssetExporter::class)
                        ->label(__('data_asset.actions.export_selected'))
                        ->icon('heroicon-o-arrow-down-tray'),

                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading(__('pages.resources.data_asset.empty_heading'))
            ->emptyStateDescription(__('pages.resources.data_asset.empty_description'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDataAssets::route('/'),
            'create' => CreateDataAsset::route('/create'),
            'view' => ViewDataAsset::route('/{record}'),
            'edit' => EditDataAsset::route('/{record}/edit'),
        ];
    }

    /**
     * @return array{index: int|null, band: string, impact: float|null, exposure: int|null, factors: array<string, int|null>, missing: list<string>, controls: array{total: int, effective: int, failed: int, unknown: int, coverage: int|null, latest: CarbonImmutable|null}}
     */
    private static function risk(DataAsset $record, bool $withControls = true): array
    {
        return app(DataAssetRisk::class)->evaluate($record, $withControls);
    }

    private static function scopeLabel(DataAsset $record): string
    {
        return match (true) {
            str_starts_with((string) $record->code, 'OM-') => __('data_asset.scope.catalog'),
            str_starts_with((string) $record->code, 'SQL-') => __('data_asset.scope.sql'),
            default => __('data_asset.scope.manual'),
        };
    }

    private static function scopeColor(DataAsset $record): string
    {
        return match (true) {
            str_starts_with((string) $record->code, 'OM-') => 'info',
            str_starts_with((string) $record->code, 'SQL-') => 'success',
            default => 'gray',
        };
    }

    private static function riskLabel(DataAsset $record): string
    {
        $risk = self::risk($record, false);

        return $risk['index'] === null
            ? __('data_asset.risk.unknown')
            : $risk['index'].' · '.__('data_asset.risk.bands.'.$risk['band']);
    }

    private static function bandColor(string $band): string
    {
        return match ($band) {
            'low' => 'success',
            'moderate' => 'warning',
            'elevated' => 'warning',
            'critical' => 'danger',
            default => 'gray',
        };
    }

    /**
     * @param  array{controls: array{total: int, effective: int, failed: int, unknown: int, coverage: int|null, latest: CarbonImmutable|null}}  $risk
     */
    private static function controlSummary(array $risk): string
    {
        $controls = $risk['controls'];

        if ($controls['total'] === 0) {
            return __('data_asset.risk.controls_none');
        }

        $parts = [__('data_asset.risk.controls_detail', [
            'effective' => $controls['effective'],
            'total' => $controls['total'],
        ])];

        if ($controls['failed'] > 0) {
            $parts[] = __('data_asset.risk.controls_failed', ['count' => $controls['failed']]);
        }

        if ($controls['unknown'] > 0) {
            $parts[] = __('data_asset.risk.controls_unknown', ['count' => $controls['unknown']]);
        }

        return implode(' · ', $parts);
    }

    /**
     * @param  array{missing: list<string>}  $risk
     */
    private static function missingSummary(array $risk): ?string
    {
        if ($risk['missing'] === []) {
            return null;
        }

        $labels = array_map(
            fn (string $field): string => (string) __('data_asset.fields.'.$field),
            $risk['missing'],
        );

        return __('data_asset.risk.missing', ['fields' => implode(', ', $labels)]);
    }

    /**
     * @param  array{factors: array<string, int|null>, exposure: int|null}  $risk
     * @return array<string, string>
     */
    private static function factorSummary(array $risk): array
    {
        $labels = [
            'sensitivity' => __('data_asset.risk.factor_sensitivity'),
            'volume' => __('data_asset.risk.factor_volume'),
            'regulatory' => __('data_asset.risk.factor_regulatory'),
            'business' => __('data_asset.risk.factor_business'),
            'exposure' => __('data_asset.risk.factor_exposure'),
        ];

        $summary = [];

        foreach ($labels as $key => $label) {
            $value = $key === 'exposure' ? $risk['exposure'] : ($risk['factors'][$key] ?? null);
            $summary[(string) $label] = $value === null ? __('data_asset.risk.unknown') : (string) $value;
        }

        return $summary;
    }
}
