<?php

namespace App\Filament\RelationManagers;

use App\Enums\ExceptionStatus;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared exception form and table for a subject relation.
 *
 * A subclass sets `$relationship = 'exceptions'` and a title. The subject is
 * set by the morph relation, so a control, vendor, asset or risk exception
 * cannot be created unattached from its record.
 */
abstract class ExceptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'exceptions';

    protected static ?string $title = 'Exceptions';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Exception Details')
                    ->schema([
                        TextInput::make('name')
                            ->label('Exception Name')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Textarea::make('description')
                            ->label('Description')
                            ->rows(3)
                            ->columnSpanFull(),
                        Textarea::make('justification')
                            ->label('Business Justification')
                            ->helperText('Explain why this exception is necessary')
                            ->required()
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Risk & Mitigation')
                    ->schema([
                        Textarea::make('risk_assessment')
                            ->label('Risk Assessment')
                            ->helperText('Describe the risks associated with granting this exception')
                            ->required()
                            ->rows(3)
                            ->columnSpanFull(),
                        Textarea::make('compensating_controls')
                            ->label('Compensating Controls')
                            ->helperText('Describe any mitigating controls in place')
                            ->required(fn (Get $get): bool => self::isApproved($get))
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),

                Section::make('Status & Dates')
                    ->schema([
                        Select::make('status')
                            ->options(ExceptionStatus::class)
                            ->default(ExceptionStatus::Pending)
                            ->required(),
                        Select::make('requested_by')
                            ->label('Requested By')
                            ->relationship('requester', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                        Select::make('approved_by')
                            ->label('Approved By')
                            ->relationship('approver', 'name')
                            ->searchable()
                            ->preload()
                            ->required(fn (Get $get): bool => self::isApproved($get))
                            ->rules(['different:requested_by'])
                            ->helperText('The approver must be a different person from the requester.')
                            ->visible(fn (Get $get) => self::isApproved($get)),
                        DatePicker::make('requested_date')
                            ->label('Requested Date')
                            ->default(now()),
                        DatePicker::make('effective_date')
                            ->label('Effective Date'),
                        DatePicker::make('expiration_date')
                            ->label('Expiration Date')
                            ->required(fn (Get $get): bool => self::isApproved($get))
                            ->helperText('Required before approval. Use a dated review or expiry, not an open-ended exception.'),
                    ])
                    ->columns(2),
            ]);
    }

    protected static function isApproved(Get $get): bool
    {
        $status = $get('status');

        return $status === ExceptionStatus::Approved
            || $status === ExceptionStatus::Approved->value;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['requester', 'approver']))
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Exception')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->limit(50),
                TextColumn::make('status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('requester.name')
                    ->label('Requested By')
                    ->formatStateUsing(fn ($record): string => $record->requester?->displayName() ?? '')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('requested_date')
                    ->label('Requested')
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('effective_date')
                    ->label('Effective')
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('expiration_date')
                    ->label('Expires')
                    ->date()
                    ->sortable()
                    ->toggleable()
                    ->placeholder('No expiration'),
                TextColumn::make('approver.name')
                    ->label('Approved By')
                    ->formatStateUsing(fn ($record): string => $record->approver?->displayName() ?? '')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(ExceptionStatus::class),
                TrashedFilter::make(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Add Exception'),
            ])
            ->recordActions([
                ViewAction::make()
                    ->hiddenLabel(),
                EditAction::make()
                    ->hiddenLabel(),
                DeleteAction::make()
                    ->hiddenLabel(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
