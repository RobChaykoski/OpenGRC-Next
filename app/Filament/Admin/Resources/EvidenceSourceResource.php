<?php

namespace App\Filament\Admin\Resources;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Filament\Admin\Resources\EvidenceSourceResource\Pages\CreateEvidenceSource;
use App\Filament\Admin\Resources\EvidenceSourceResource\Pages\EditEvidenceSource;
use App\Filament\Admin\Resources\EvidenceSourceResource\Pages\ListEvidenceSources;
use App\Filament\Admin\Resources\EvidenceSourceResource\Pages\ViewEvidenceSource;
use App\Jobs\CollectEvidenceJob;
use App\Models\EvidenceSource;
use App\Services\Evidence\ConnectorRegistry;
use App\Services\Evidence\Connectors\GophishConnector;
use App\Services\Evidence\SourceConfigurationResolver;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

/**
 * Admin-only source configuration. Connector-specific fields are shown per
 * type; the password is never hydrated back into the form.
 */
class EvidenceSourceResource extends Resource
{
    protected static ?string $model = EvidenceSource::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-server-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'Evidence';

    protected static ?int $navigationSort = 39;

    public static function getNavigationLabel(): string
    {
        return __('evidence.source.navigation');
    }

    public static function getModelLabel(): string
    {
        return __('evidence.source.model');
    }

    public static function getPluralModelLabel(): string
    {
        return __('evidence.source.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('evidence.source.sections.source'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label(__('evidence.source.form.name'))
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),

                        Select::make('type')
                            ->label(__('evidence.source.form.type'))
                            ->options(EvidenceSourceType::class)
                            ->required()
                            ->live()
                            ->default(EvidenceSourceType::Patchmon),

                        Toggle::make('enabled')
                            ->label(__('evidence.source.form.enabled'))
                            ->default(true),

                        Select::make('owner_id')
                            ->label(__('evidence.source.form.owner'))
                            ->relationship('owner', 'name')
                            ->searchable()
                            ->preload(),

                        TextInput::make('schedule')
                            ->label(__('evidence.source.form.schedule'))
                            ->helperText(__('evidence.source.form.schedule_help'))
                            ->maxLength(64),

                        TextInput::make('secret_reference')
                            ->label(__('evidence.source.form.secret_reference'))
                            ->helperText(__('evidence.source.form.secret_reference_help'))
                            ->placeholder('openbao://secret/opengrc/wazuh-api')
                            ->maxLength(512)
                            ->rule('regex:/^openbao:\/\/[A-Za-z0-9._\-\/]+$/')
                            ->columnSpanFull(),
                    ]),

                Section::make(__('evidence.source.sections.connection'))
                    ->columns(2)
                    ->visible(fn (Get $get): bool => self::hasConnectionFields($get))
                    ->schema([
                        TextInput::make('configuration.base_url')
                            ->label(__('evidence.source.form.base_url'))
                            ->helperText(fn (Get $get): string => match (true) {
                                self::isWazuh($get) => __('evidence.source.form.base_url_help_wazuh'),
                                self::isOpenMetadata($get) => __('evidence.source.form.base_url_help_openmetadata'),
                                self::isGophish($get) => __('evidence.source.form.base_url_help_gophish'),
                                self::isOpnsense($get) => __('evidence.source.form.base_url_help_opnsense'),
                                default => __('evidence.source.form.base_url_help'),
                            })
                            ->required(fn (Get $get): bool => self::hasConnectionFields($get))
                            ->url(),

                        TextInput::make('configuration.username')
                            ->label(__('evidence.source.form.username'))
                            ->visible(fn (Get $get): bool => self::usesUsernamePassword($get))
                            ->required(fn (Get $get): bool => self::usesUsernamePassword($get)
                                && blank($get('secret_reference')))
                            ->maxLength(255),

                        TextInput::make('configuration.password')
                            ->label(__('evidence.source.form.password'))
                            ->helperText(__('evidence.source.form.password_help'))
                            ->password()
                            ->revealable()
                            ->visible(fn (Get $get): bool => self::usesUsernamePassword($get))
                            ->required(fn (string $operation, Get $get): bool => $operation === 'create'
                                && self::usesUsernamePassword($get)
                                && blank($get('secret_reference')))
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->afterStateHydrated(function (TextInput $component): void {
                                // Never send the stored credential to the browser.
                                $component->state(null);
                            }),

                        TextInput::make('configuration.key')
                            ->label(__('evidence.source.form.api_key'))
                            ->helperText(__('evidence.source.form.api_key_help'))
                            ->password()
                            ->revealable()
                            ->visible(fn (Get $get): bool => self::isOpnsense($get))
                            ->required(fn (string $operation, Get $get): bool => $operation === 'create'
                                && self::isOpnsense($get)
                                && blank($get('secret_reference')))
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->afterStateHydrated(function (TextInput $component): void {
                                // Never send the stored API key to the browser.
                                $component->state(null);
                            }),

                        TextInput::make('configuration.secret')
                            ->label(__('evidence.source.form.api_secret'))
                            ->helperText(__('evidence.source.form.api_secret_help'))
                            ->password()
                            ->revealable()
                            ->visible(fn (Get $get): bool => self::isOpnsense($get))
                            ->required(fn (string $operation, Get $get): bool => $operation === 'create'
                                && self::isOpnsense($get)
                                && blank($get('secret_reference')))
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->afterStateHydrated(function (TextInput $component): void {
                                // Never send the stored API secret to the browser.
                                $component->state(null);
                            }),

                        TextInput::make('configuration.token')
                            ->label(__('evidence.source.form.token'))
                            ->helperText(fn (Get $get): string => self::isGophish($get)
                                ? __('evidence.source.form.token_help_gophish')
                                : __('evidence.source.form.token_help'))
                            ->password()
                            ->revealable()
                            ->visible(fn (Get $get): bool => self::usesToken($get))
                            ->required(fn (string $operation, Get $get): bool => $operation === 'create'
                                && self::usesToken($get)
                                && blank($get('secret_reference')))
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->afterStateHydrated(function (TextInput $component): void {
                                // Never send the stored API token to the browser.
                                $component->state(null);
                            })
                            ->columnSpanFull(),

                        TextInput::make('configuration.ca_bundle')
                            ->label(__('evidence.source.form.ca_bundle'))
                            ->helperText(__('evidence.source.form.ca_bundle_help'))
                            ->maxLength(1024)
                            ->columnSpanFull(),

                        TextInput::make('configuration.control_identifier')
                            ->label(__('evidence.source.form.control_identifier'))
                            ->helperText(__('evidence.source.form.control_identifier_help'))
                            ->maxLength(255),

                        TextInput::make('configuration.timeout')
                            ->label(__('evidence.source.form.timeout'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(120)
                            ->default(15),

                        TextInput::make('configuration.agent_group')
                            ->label(__('evidence.source.form.agent_group'))
                            ->helperText(__('evidence.source.form.agent_group_help'))
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => self::isWazuh($get))
                            ->dehydrated(fn (Get $get): bool => self::isWazuh($get)),

                        TextInput::make('configuration.max_agents')
                            ->label(__('evidence.source.form.max_agents'))
                            ->helperText(__('evidence.source.form.max_agents_help'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(50000)
                            ->default(10000)
                            ->visible(fn (Get $get): bool => self::isWazuh($get))
                            ->dehydrated(fn (Get $get): bool => self::isWazuh($get)),

                        Toggle::make('configuration.collect_fim')
                            ->label(__('evidence.source.form.collect_fim'))
                            ->helperText(__('evidence.source.form.collect_fim_help'))
                            ->default(true)
                            ->visible(fn (Get $get): bool => self::isWazuh($get))
                            ->dehydrated(fn (Get $get): bool => self::isWazuh($get)),

                        Toggle::make('configuration.collect_rootcheck')
                            ->label(__('evidence.source.form.collect_rootcheck'))
                            ->helperText(__('evidence.source.form.collect_rootcheck_help'))
                            ->default(true)
                            ->visible(fn (Get $get): bool => self::isWazuh($get))
                            ->dehydrated(fn (Get $get): bool => self::isWazuh($get)),

                        Toggle::make('configuration.collect_patch_policies')
                            ->label(__('evidence.source.form.collect_patch_policies'))
                            ->helperText(__('evidence.source.form.collect_patch_policies_help'))
                            ->default(false)
                            ->live()
                            ->visible(fn (Get $get): bool => self::isPatchmon($get))
                            ->dehydrated(fn (Get $get): bool => self::isPatchmon($get)),

                        TextInput::make('configuration.patching_username')
                            ->label(__('evidence.source.form.patching_username'))
                            ->helperText(__('evidence.source.form.patching_username_help'))
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => self::isPatchmon($get) && self::collectsPatchPolicies($get))
                            ->required(fn (Get $get): bool => self::isPatchmon($get)
                                && self::collectsPatchPolicies($get)
                                && blank($get('secret_reference')))
                            ->dehydrated(fn (Get $get): bool => self::isPatchmon($get) && self::collectsPatchPolicies($get)),

                        TextInput::make('configuration.patching_password')
                            ->label(__('evidence.source.form.patching_password'))
                            ->helperText(__('evidence.source.form.patching_password_help'))
                            ->password()
                            ->revealable()
                            ->visible(fn (Get $get): bool => self::isPatchmon($get) && self::collectsPatchPolicies($get))
                            ->required(fn (string $operation, Get $get): bool => $operation === 'create'
                                && self::isPatchmon($get)
                                && self::collectsPatchPolicies($get)
                                && blank($get('secret_reference')))
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->afterStateHydrated(function (TextInput $component): void {
                                // Never send the stored policy password to the browser.
                                $component->state(null);
                            }),

                        TextInput::make('configuration.lookback_days')
                            ->label(__('evidence.source.form.lookback_days'))
                            ->helperText(__('evidence.source.form.lookback_days_help'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->default(GophishConnector::DEFAULT_LOOKBACK_DAYS)
                            ->visible(fn (Get $get): bool => self::isGophish($get))
                            ->dehydrated(fn (Get $get): bool => self::isGophish($get)),

                        TextInput::make('configuration.max_campaigns')
                            ->label(__('evidence.source.form.max_campaigns'))
                            ->helperText(__('evidence.source.form.max_campaigns_help'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(500)
                            ->default(GophishConnector::DEFAULT_MAX_CAMPAIGNS)
                            ->visible(fn (Get $get): bool => self::isGophish($get))
                            ->dehydrated(fn (Get $get): bool => self::isGophish($get)),
                    ]),

                Section::make(__('evidence.source.sections.connection'))
                    ->visible(fn (Get $get): bool => ! self::hasConnectionFields($get))
                    ->schema([
                        Placeholder::make('no_connector')
                            ->label('')
                            ->content(__('evidence.source.form.no_connector')),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['owner'])
                ->withMax('records', 'collected_at')
                ->withCount('records'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('evidence.source.form.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('type')
                    ->label(__('evidence.source.form.type'))
                    ->badge()
                    ->formatStateUsing(fn ($state): ?string => $state?->getLabel())
                    ->searchable(false)
                    ->sortable(),

                IconColumn::make('enabled')
                    ->label(__('evidence.source.form.enabled'))
                    ->boolean(),

                TextColumn::make('health_status')
                    ->label(__('evidence.source.table.health'))
                    ->badge()
                    ->formatStateUsing(function ($state, EvidenceSource $record): ?string {
                        if ($record->isPushSource()) {
                            return (int) $record->getAttribute('records_count') > 0
                                ? __('evidence.source.table.push_received')
                                : __('evidence.source.table.push_no_data');
                        }

                        return $state?->getLabel();
                    })
                    ->color(function ($state, EvidenceSource $record): ?string {
                        if ($record->isPushSource()) {
                            return (int) $record->getAttribute('records_count') > 0 ? 'success' : 'gray';
                        }

                        $color = $state?->getColor();

                        return is_string($color) ? $color : 'gray';
                    })
                    ->searchable(false)
                    ->sortable(),

                TextColumn::make('last_run_at')
                    ->label(__('evidence.source.table.last_run'))
                    ->since()
                    ->placeholder(__('evidence.source.table.never'))
                    ->sortable(),

                TextColumn::make('latest_evidence_at')
                    ->label(__('evidence.source.table.last_evidence'))
                    ->state(fn (EvidenceSource $record): ?string => $record->getAttribute('records_max_collected_at'))
                    ->formatStateUsing(fn (?string $state): string => filled($state)
                        ? CarbonImmutable::parse($state)->diffForHumans()
                        : __('evidence.source.table.never'))
                    ->placeholder(__('evidence.source.table.never'))
                    ->sortable(false),

                TextColumn::make('owner.name')
                    ->label(__('evidence.source.form.owner'))
                    ->placeholder('Unassigned')
                    ->searchable(),

                TextColumn::make('updated_at')
                    ->label(__('evidence.rule.table.updated_at'))
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label(__('evidence.source.form.type'))
                    ->options(EvidenceSourceType::class),

                SelectFilter::make('enabled')
                    ->label(__('evidence.source.form.enabled'))
                    ->options(['1' => 'Enabled', '0' => 'Disabled']),

                SelectFilter::make('owner_id')
                    ->label(__('evidence.source.form.owner'))
                    ->relationship('owner', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::testAction(),
                self::runAction(),
                DeleteAction::make(),
            ])
            ->defaultSort('name')
            ->emptyStateHeading(__('evidence.source.table.empty_heading'))
            ->emptyStateDescription(__('evidence.source.table.empty_description'));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('evidence.source.sections.source'))
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')
                            ->label(__('evidence.source.form.name')),

                        TextEntry::make('type')
                            ->label(__('evidence.source.form.type'))
                            ->badge()
                            ->formatStateUsing(fn ($state): ?string => $state?->getLabel()),

                        TextEntry::make('enabled')
                            ->label(__('evidence.source.form.enabled'))
                            ->badge()
                            ->formatStateUsing(fn ($state): string => $state ? 'Enabled' : 'Disabled')
                            ->color(fn ($state): string => $state ? 'success' : 'gray'),

                        TextEntry::make('owner.name')
                            ->label(__('evidence.source.form.owner'))
                            ->placeholder('Unassigned'),

                        TextEntry::make('health_status')
                            ->label(__('evidence.source.table.health'))
                            ->badge()
                            ->formatStateUsing(fn ($state): ?string => $state?->getLabel())
                            ->color(fn ($state): ?string => $state?->getColor()),

                        TextEntry::make('last_run_at')
                            ->label(__('evidence.source.table.last_run'))
                            ->dateTime('M j, Y H:i')
                            ->placeholder(__('evidence.source.table.never')),

                        TextEntry::make('last_attempt_at')
                            ->label(__('evidence.source.table.last_attempt'))
                            ->dateTime('M j, Y H:i')
                            ->placeholder(__('evidence.source.table.never')),

                        TextEntry::make('last_successful_at')
                            ->label(__('evidence.source.table.last_success'))
                            ->dateTime('M j, Y H:i')
                            ->placeholder(__('evidence.source.table.never')),

                        TextEntry::make('schedule')
                            ->label(__('evidence.source.form.schedule'))
                            ->placeholder(__('evidence.source.infolist.schedule_automatic')),

                        TextEntry::make('secret_reference')
                            ->label(__('evidence.source.form.secret_reference'))
                            ->placeholder(__('evidence.source.infolist.no_secret_reference')),
                    ]),

                Section::make(__('evidence.source.sections.connection'))
                    ->columns(3)
                    ->visible(fn (EvidenceSource $record): bool => in_array($record->type, [
                        EvidenceSourceType::Patchmon,
                        EvidenceSourceType::Wazuh,
                        EvidenceSourceType::OpenMetadata,
                        EvidenceSourceType::Gophish,
                        EvidenceSourceType::Opnsense,
                    ], true))
                    ->schema([
                        TextEntry::make('configuration.base_url')
                            ->label(__('evidence.source.form.base_url'))
                            ->placeholder('—'),

                        TextEntry::make('configuration.username')
                            ->label(__('evidence.source.form.username'))
                            ->visible(fn (EvidenceSource $record): bool => ! in_array($record->type, [
                                EvidenceSourceType::OpenMetadata,
                                EvidenceSourceType::Gophish,
                                EvidenceSourceType::Opnsense,
                            ], true))
                            ->placeholder('—'),

                        TextEntry::make('configuration.key')
                            ->label(__('evidence.source.form.api_key'))
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Opnsense)
                            ->placeholder('—'),

                        TextEntry::make('configuration.ca_bundle')
                            ->label(__('evidence.source.form.ca_bundle'))
                            ->placeholder(__('evidence.source.form.ca_bundle_help'))
                            ->columnSpanFull(),

                        TextEntry::make('configuration.control_identifier')
                            ->label(__('evidence.source.form.control_identifier'))
                            ->placeholder('—'),

                        TextEntry::make('configuration.agent_group')
                            ->label(__('evidence.source.form.agent_group'))
                            ->placeholder(__('evidence.source.form.agent_group_none'))
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Wazuh),

                        TextEntry::make('configuration.max_agents')
                            ->label(__('evidence.source.form.max_agents'))
                            ->placeholder('10,000')
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Wazuh),

                        TextEntry::make('configuration.collect_fim')
                            ->label(__('evidence.source.form.collect_fim'))
                            ->state(fn (EvidenceSource $record): string => ($record->configuration['collect_fim'] ?? true)
                                ? __('evidence.source.infolist.enabled')
                                : __('evidence.source.infolist.disabled'))
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Wazuh),

                        TextEntry::make('configuration.collect_rootcheck')
                            ->label(__('evidence.source.form.collect_rootcheck'))
                            ->state(fn (EvidenceSource $record): string => ($record->configuration['collect_rootcheck'] ?? true)
                                ? __('evidence.source.infolist.enabled')
                                : __('evidence.source.infolist.disabled'))
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Wazuh),

                        TextEntry::make('configuration.collect_patch_policies')
                            ->label(__('evidence.source.form.collect_patch_policies'))
                            ->state(fn (EvidenceSource $record): string => ($record->configuration['collect_patch_policies'] ?? false)
                                ? __('evidence.source.infolist.enabled')
                                : __('evidence.source.infolist.disabled'))
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Patchmon),

                        TextEntry::make('configuration.patching_username')
                            ->label(__('evidence.source.form.patching_username'))
                            ->placeholder('—')
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Patchmon),

                        TextEntry::make('configuration.lookback_days')
                            ->label(__('evidence.source.form.lookback_days'))
                            ->placeholder((string) GophishConnector::DEFAULT_LOOKBACK_DAYS)
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Gophish),

                        TextEntry::make('configuration.max_campaigns')
                            ->label(__('evidence.source.form.max_campaigns'))
                            ->placeholder((string) GophishConnector::DEFAULT_MAX_CAMPAIGNS)
                            ->visible(fn (EvidenceSource $record): bool => $record->type === EvidenceSourceType::Gophish),

                        TextEntry::make('credential')
                            ->label(__('evidence.source.infolist.credential'))
                            ->state(fn (EvidenceSource $record): string => $record->hasSecretReference()
                                ? __('evidence.source.infolist.openbao')
                                : (filled($record->configuration['password'] ?? null)
                                    || filled($record->configuration['token'] ?? null)
                                    || filled($record->configuration['patching_password'] ?? null)
                                    || filled($record->configuration['key'] ?? null)
                                    || filled($record->configuration['secret'] ?? null)
                                    ? __('evidence.source.infolist.configured')
                                    : __('evidence.source.infolist.not_set')))
                            ->badge()
                            ->color(fn (string $state): string => in_array($state, [
                                __('evidence.source.infolist.configured'),
                                __('evidence.source.infolist.openbao'),
                            ], true) ? 'success' : 'gray'),
                    ]),
            ]);
    }

    public static function testAction(): Action
    {
        return Action::make('testConnection')
            ->label(__('evidence.source.actions.test'))
            ->icon('heroicon-o-signal')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('evidence.source.actions.test_description'))
            ->authorize(fn (): bool => auth()->user()?->isAdmin() ?? false)
            ->visible(fn (EvidenceSource $record): bool => app(ConnectorRegistry::class)->has($record->type))
            ->action(function (EvidenceSource $record): void {
                $counts = [
                    ControlStatus::Effective->value => 0,
                    ControlStatus::Failed->value => 0,
                    ControlStatus::Unknown->value => 0,
                ];
                $seen = 0;

                try {
                    $resolved = app(SourceConfigurationResolver::class)->resolve($record);

                    foreach (app(ConnectorRegistry::class)->for($record)->collect($resolved) as $evidence) {
                        if (! $evidence instanceof NormalisedEvidence) {
                            throw new \InvalidArgumentException(
                                'A connector must yield only '.NormalisedEvidence::class.' instances.'
                            );
                        }

                        $seen++;
                        $status = $evidence->status instanceof ControlStatus
                            ? $evidence->status->value
                            : ControlStatus::Unknown->value;
                        $counts[$status] = ($counts[$status] ?? 0) + 1;
                    }

                    Notification::make()
                        ->title(__('evidence.source.notifications.test_ok'))
                        ->body(__('evidence.source.notifications.test_result', [
                            'seen' => $seen,
                            'effective' => $counts[ControlStatus::Effective->value],
                            'failed' => $counts[ControlStatus::Failed->value],
                            'unknown' => $counts[ControlStatus::Unknown->value],
                        ]))
                        ->success()
                        ->send();
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title(__('evidence.source.notifications.test_failed'))
                        ->body(Str::limit($exception->getMessage(), 200))
                        ->danger()
                        ->send();
                }
            });
    }

    public static function runAction(): Action
    {
        return Action::make('runCollection')
            ->label(__('evidence.source.actions.run'))
            ->icon('heroicon-o-play')
            ->requiresConfirmation()
            ->modalDescription(__('evidence.source.actions.run_description'))
            ->authorize(fn (): bool => auth()->user()?->isAdmin() ?? false)
            ->visible(fn (EvidenceSource $record): bool => $record->isEnabled()
                && app(ConnectorRegistry::class)->has($record->type))
            ->action(function (EvidenceSource $record): void {
                CollectEvidenceJob::dispatch($record->getKey());

                Notification::make()
                    ->title(__('evidence.source.notifications.queued'))
                    ->success()
                    ->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEvidenceSources::route('/'),
            'create' => CreateEvidenceSource::route('/create'),
            'view' => ViewEvidenceSource::route('/{record}'),
            'edit' => EditEvidenceSource::route('/{record}/edit'),
        ];
    }

    protected static function isPatchmon(Get $get): bool
    {
        return self::isType($get, EvidenceSourceType::Patchmon);
    }

    protected static function isWazuh(Get $get): bool
    {
        return self::isType($get, EvidenceSourceType::Wazuh);
    }

    protected static function isOpenMetadata(Get $get): bool
    {
        return self::isType($get, EvidenceSourceType::OpenMetadata);
    }

    protected static function isGophish(Get $get): bool
    {
        return self::isType($get, EvidenceSourceType::Gophish);
    }

    protected static function isOpnsense(Get $get): bool
    {
        return self::isType($get, EvidenceSourceType::Opnsense);
    }

    protected static function collectsPatchPolicies(Get $get): bool
    {
        $value = $get('configuration.collect_patch_policies');

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * Connectors that authenticate with a base URL and a shared secret.
     */
    protected static function hasConnectionFields(Get $get): bool
    {
        return self::isPatchmon($get)
            || self::isWazuh($get)
            || self::isOpenMetadata($get)
            || self::isGophish($get)
            || self::isOpnsense($get);
    }

    /**
     * PatchMon and Wazuh use a username/password pair; OpenMetadata and Gophish
     * use an API token. The token is a secret too, so it is never hydrated into
     * the form.
     */
    protected static function usesUsernamePassword(Get $get): bool
    {
        return self::isPatchmon($get) || self::isWazuh($get);
    }

    protected static function usesToken(Get $get): bool
    {
        return self::isOpenMetadata($get) || self::isGophish($get);
    }

    protected static function isType(Get $get, EvidenceSourceType $type): bool
    {
        $value = $get('type');

        return $value instanceof EvidenceSourceType
            ? $value === $type
            : $value === $type->value;
    }
}
