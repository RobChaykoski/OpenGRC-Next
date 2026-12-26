<?php

namespace App\Filament\Resources;

use App\Enums\EffortLevel;
use App\Enums\ImpactLevel;
use App\Enums\PracticeStatus;
use App\Filament\Resources\PracticeResource\Pages\CreatePractice;
use App\Filament\Resources\PracticeResource\Pages\EditPractice;
use App\Filament\Resources\PracticeResource\Pages\ListPractices;
use App\Filament\Resources\PracticeResource\RelationManagers\ControlsRelationManager;
use App\Filament\Resources\PracticeResource\RelationManagers\LanguageContentsRelationManager;
use App\Models\Practice;
use App\Services\Language\PracticePublisher;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The plain-language practice register.
 *
 * Drafts can be incomplete. Publishing runs the language gate in
 * PracticePublisher, so a practice users are asked to follow has all four
 * layers and a readable business and operational description.
 */
class PracticeResource extends Resource
{
    protected static ?string $model = Practice::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-check-badge';

    protected static ?string $navigationLabel = 'Practices';

    protected static string|\UnitEnum|null $navigationGroup = 'Compliance';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Practice')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->required()
                            ->maxLength(40)
                            ->unique(ignoreRecord: true),
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('slug')
                            ->required()
                            ->maxLength(120)
                            ->unique(ignoreRecord: true),
                        Select::make('category')
                            ->required()
                            ->options((array) config('language_layers.categories', [])),
                        Select::make('status')
                            ->required()
                            ->enum(PracticeStatus::class)
                            ->options(PracticeStatus::class)
                            ->default(PracticeStatus::Draft),
                        Select::make('owner_id')
                            ->label('Responsible person')
                            ->relationship('owner', 'name')
                            ->searchable()
                            ->preload(),
                        Select::make('effort')
                            ->enum(EffortLevel::class)
                            ->options(EffortLevel::class),
                        Select::make('impact')
                            ->enum(ImpactLevel::class)
                            ->options(ImpactLevel::class),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount(['controls', 'evidenceRecords']))
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('category')
                    ->formatStateUsing(fn (?string $state): string => (string) (config('language_layers.categories.'.$state) ?? $state))
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('language_score')
                    ->label('Language score')
                    ->badge()
                    ->color(fn (?int $state): string => match (true) {
                        $state === null => 'gray',
                        $state >= 95 => 'success',
                        $state >= 80 => 'info',
                        $state >= 60 => 'warning',
                        default => 'danger',
                    })
                    ->sortable(),
                TextColumn::make('controls_count')
                    ->label('Controls')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('evidence_records_count')
                    ->label('Proof')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('published_at')
                    ->label('Published')
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                self::publishAction(),
                self::unpublishAction(),
                DeleteAction::make()
                    ->visible(fn (Practice $record): bool => $record->isDeletable()),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            LanguageContentsRelationManager::class,
            ControlsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPractices::route('/'),
            'create' => CreatePractice::route('/create'),
            'edit' => EditPractice::route('/{record}/edit'),
        ];
    }

    public static function publishAction(): Action
    {
        return Action::make('publish')
            ->label('Publish')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (Practice $record): bool => ! $record->isPublished())
            ->action(function (Practice $record): void {
                try {
                    $report = app(PracticePublisher::class)->publish($record);

                    Notification::make()
                        ->title('Practice published')
                        ->body('Language score '.$report->score.' ('.$report->band.').')
                        ->success()
                        ->send();
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('This practice is not ready to publish')
                        ->body(implode(' ', $exception->validator->errors()->all()))
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    public static function unpublishAction(): Action
    {
        return Action::make('unpublish')
            ->label('Unpublish')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (Practice $record): bool => $record->isPublished())
            ->action(function (Practice $record): void {
                app(PracticePublisher::class)->unpublish($record);

                Notification::make()
                    ->title('Practice returned to draft')
                    ->success()
                    ->send();
            });
    }
}
