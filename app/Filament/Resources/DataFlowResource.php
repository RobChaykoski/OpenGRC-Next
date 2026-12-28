<?php

namespace App\Filament\Resources;

use App\Enums\DataFlowDirection;
use App\Enums\DataFlowFrequency;
use App\Enums\DataFlowMethod;
use App\Enums\DataFlowProvenance;
use App\Filament\Resources\DataFlowResource\Pages\CreateDataFlow;
use App\Filament\Resources\DataFlowResource\Pages\EditDataFlow;
use App\Filament\Resources\DataFlowResource\Pages\ListDataFlows;
use App\Filament\Resources\DataFlowResource\Pages\ViewDataFlow;
use App\Models\DataFlow;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Data movement between governed objects. A flow is a record, not an inferred
 * line: volume and encryption stay Unknown when nobody has measured them.
 */
class DataFlowResource extends Resource
{
    protected static ?string $model = DataFlow::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static string|\UnitEnum|null $navigationGroup = 'Registers';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return __('data_flow.navigation.label');
    }

    public static function getModelLabel(): string
    {
        return __('data_flow.model.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('data_flow.model.plural_label');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('data_flow.sections.identity'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label(__('data_flow.fields.code'))
                            ->helperText(__('data_flow.helpers.code'))
                            ->required()
                            ->maxLength(32)
                            ->unique(ignoreRecord: true),

                        TextInput::make('name')
                            ->label(__('data_flow.fields.name'))
                            ->required()
                            ->maxLength(255),

                        Select::make('data_asset_id')
                            ->label(__('data_flow.fields.data_asset'))
                            ->relationship('dataAsset', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                    ]),

                Section::make(__('data_flow.sections.endpoints'))
                    ->columns(2)
                    ->schema([
                        Select::make('source_type')
                            ->label(__('data_flow.fields.source_type'))
                            ->helperText(__('data_flow.helpers.source'))
                            ->options(DataFlow::nodeTypeOptions())
                            ->in(array_keys(DataFlow::nodeTypeOptions()))
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('source_id', null)),

                        Select::make('source_id')
                            ->label(__('data_flow.fields.source_id'))
                            ->options(fn (Get $get): array => self::nodeOptions($get('source_type')))
                            ->searchable()
                            ->required(),

                        Select::make('target_type')
                            ->label(__('data_flow.fields.target_type'))
                            ->helperText(__('data_flow.helpers.target'))
                            ->options(DataFlow::nodeTypeOptions())
                            ->in(array_keys(DataFlow::nodeTypeOptions()))
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('target_id', null)),

                        Select::make('target_id')
                            ->label(__('data_flow.fields.target_id'))
                            ->options(fn (Get $get): array => self::nodeOptions($get('target_type')))
                            ->searchable()
                            ->required(),
                    ]),

                Section::make(__('data_flow.sections.movement'))
                    ->columns(2)
                    ->schema([
                        Select::make('direction')
                            ->label(__('data_flow.fields.direction'))
                            ->options(collect(DataFlowDirection::cases())->mapWithKeys(
                                fn (DataFlowDirection $case): array => [$case->value => $case->getLabel()],
                            ))
                            ->required(),

                        Select::make('method')
                            ->label(__('data_flow.fields.method'))
                            ->options(collect(DataFlowMethod::cases())->mapWithKeys(
                                fn (DataFlowMethod $case): array => [$case->value => $case->getLabel()],
                            ))
                            ->required(),

                        Select::make('frequency')
                            ->label(__('data_flow.fields.frequency'))
                            ->options(collect(DataFlowFrequency::cases())->mapWithKeys(
                                fn (DataFlowFrequency $case): array => [$case->value => $case->getLabel()],
                            ))
                            ->required(),

                        TextInput::make('records_per_month')
                            ->label(__('data_flow.fields.records_per_month'))
                            ->helperText(__('data_flow.helpers.records_per_month'))
                            ->numeric()
                            ->minValue(0),

                        Select::make('encrypted')
                            ->label(__('data_flow.fields.encrypted'))
                            ->helperText(__('data_flow.helpers.encrypted'))
                            ->options([
                                1 => __('data_flow.options.encrypted.yes'),
                                0 => __('data_flow.options.encrypted.no'),
                            ])
                            ->placeholder(__('data_flow.options.unknown'))
                            ->nullable(),

                        TextInput::make('encryption_protocol')
                            ->label(__('data_flow.fields.encryption_protocol'))
                            ->maxLength(64),
                    ]),

                Section::make(__('data_flow.sections.governance'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('purpose')
                            ->label(__('data_flow.fields.purpose'))
                            ->maxLength(255),

                        Select::make('provenance')
                            ->label(__('data_flow.fields.provenance'))
                            ->helperText(__('data_flow.helpers.provenance'))
                            ->options(collect(DataFlowProvenance::cases())->mapWithKeys(
                                fn (DataFlowProvenance $case): array => [$case->value => $case->getLabel()],
                            ))
                            ->required(),

                        DatePicker::make('last_verified_at')
                            ->label(__('data_flow.fields.last_verified_at')),

                        Select::make('owner_id')
                            ->label(__('data_flow.fields.owner'))
                            ->relationship('owner', 'name')
                            ->searchable()
                            ->preload(),

                        Toggle::make('is_active')
                            ->label(__('data_flow.fields.is_active'))
                            ->default(true),

                        Textarea::make('notes')
                            ->label(__('data_flow.fields.notes'))
                            ->maxLength(65535)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('data_flow.sections.identity'))
                    ->columns(2)
                    ->schema([
                        TextEntry::make('code')->label(__('data_flow.fields.code')),
                        TextEntry::make('name')->label(__('data_flow.fields.name')),
                        TextEntry::make('dataAsset.name')->label(__('data_flow.fields.data_asset')),
                    ]),

                Section::make(__('data_flow.sections.endpoints'))
                    ->columns(2)
                    ->schema([
                        TextEntry::make('source_label')
                            ->label(__('data_flow.fields.source_id'))
                            ->state(fn (DataFlow $record): string => $record->sourceLabel()),
                        TextEntry::make('target_label')
                            ->label(__('data_flow.fields.target_id'))
                            ->state(fn (DataFlow $record): string => $record->targetLabel()),
                    ]),

                Section::make(__('data_flow.sections.movement'))
                    ->columns(3)
                    ->schema([
                        TextEntry::make('direction')
                            ->label(__('data_flow.fields.direction'))
                            ->badge()
                            ->formatStateUsing(fn (DataFlowDirection $state): string => $state->getLabel()),
                        TextEntry::make('method')
                            ->label(__('data_flow.fields.method'))
                            ->formatStateUsing(fn (DataFlowMethod $state): string => $state->getLabel()),
                        TextEntry::make('frequency')
                            ->label(__('data_flow.fields.frequency'))
                            ->formatStateUsing(fn (DataFlowFrequency $state): string => $state->getLabel()),
                        TextEntry::make('records_per_month')
                            ->label(__('data_flow.fields.records_per_month'))
                            ->numeric()
                            ->placeholder(__('data_flow.options.unknown')),
                        TextEntry::make('encrypted')
                            ->label(__('data_flow.fields.encrypted'))
                            ->badge()
                            ->state(fn (DataFlow $record): string => match ($record->encrypted) {
                                true => __('data_flow.options.encrypted.yes'),
                                false => __('data_flow.options.encrypted.no'),
                                null => __('data_flow.options.unknown'),
                            })
                            ->color(fn (DataFlow $record): string => match ($record->encrypted) {
                                true => 'success',
                                false => 'danger',
                                null => 'gray',
                            }),
                        TextEntry::make('encryption_protocol')
                            ->label(__('data_flow.fields.encryption_protocol'))
                            ->placeholder('—'),
                    ]),

                Section::make(__('data_flow.sections.governance'))
                    ->columns(2)
                    ->schema([
                        TextEntry::make('purpose')->label(__('data_flow.fields.purpose'))->placeholder('—'),
                        TextEntry::make('provenance')
                            ->label(__('data_flow.fields.provenance'))
                            ->badge()
                            ->formatStateUsing(fn (DataFlowProvenance $state): string => $state->getLabel())
                            ->color(fn (DataFlowProvenance $state): string => $state->getColor()),
                        TextEntry::make('last_verified_at')
                            ->label(__('data_flow.fields.last_verified_at'))
                            ->date()
                            ->placeholder('—'),
                        TextEntry::make('owner.name')->label(__('data_flow.fields.owner'))->placeholder('—'),
                        TextEntry::make('notes')
                            ->label(__('data_flow.fields.notes'))
                            ->columnSpanFull()
                            ->placeholder('—'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label(__('data_flow.table.code'))->searchable()->sortable(),
                TextColumn::make('name')->label(__('data_flow.table.name'))->searchable()->sortable(),
                TextColumn::make('dataAsset.name')->label(__('data_flow.table.asset'))->searchable(),
                TextColumn::make('route')
                    ->label(__('data_flow.table.route'))
                    ->state(fn (DataFlow $record): string => $record->sourceLabel().' → '.$record->targetLabel())
                    ->searchable(false)
                    ->sortable(false),
                TextColumn::make('direction')
                    ->label(__('data_flow.table.direction'))
                    ->badge()
                    ->formatStateUsing(fn (DataFlowDirection $state): string => $state->getLabel())
                    ->sortable(),
                TextColumn::make('method')
                    ->label(__('data_flow.table.method'))
                    ->formatStateUsing(fn (DataFlowMethod $state): string => $state->getLabel())
                    ->sortable(),
                TextColumn::make('records_per_month')
                    ->label(__('data_flow.table.records'))
                    ->numeric()
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('encrypted')
                    ->label(__('data_flow.table.encrypted'))
                    ->state(fn (DataFlow $record): string => match ($record->encrypted) {
                        true => __('data_flow.options.encrypted.yes'),
                        false => __('data_flow.options.encrypted.no'),
                        null => __('data_flow.options.unknown'),
                    })
                    ->badge()
                    ->color(fn (DataFlow $record): string => match ($record->encrypted) {
                        true => 'success',
                        false => 'danger',
                        null => 'gray',
                    })
                    ->sortable(false),
                TextColumn::make('is_active')
                    ->label(__('data_flow.table.active'))
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? __('data_flow.options.active') : __('data_flow.options.inactive'))
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('direction')
                    ->label(__('data_flow.fields.direction'))
                    ->options(collect(DataFlowDirection::cases())->mapWithKeys(
                        fn (DataFlowDirection $case): array => [$case->value => $case->getLabel()],
                    )),
                TernaryFilter::make('is_active')->label(__('data_flow.fields.is_active')),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading(__('pages.resources.data_flow.empty_heading'))
            ->emptyStateDescription(__('pages.resources.data_flow.empty_description'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDataFlows::route('/'),
            'create' => CreateDataFlow::route('/create'),
            'view' => ViewDataFlow::route('/{record}'),
            'edit' => EditDataFlow::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['source', 'target', 'dataAsset']);
    }

    /**
     * @return array<int|string, string>
     */
    private static function nodeOptions(?string $type): array
    {
        if (! is_string($type) || ! in_array($type, DataFlow::NODE_TYPES, true)) {
            return [];
        }

        /** @var class-string<Model> $type */
        return $type::query()
            ->orderBy('name')
            ->limit(200)
            ->pluck('name', 'id')
            ->all();
    }
}
