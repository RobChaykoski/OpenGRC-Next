<?php

namespace App\Filament\Resources\PracticeResource\RelationManagers;

use App\Enums\PracticeMappingType;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The framework controls a practice supports.
 *
 * A mapping is a judgement, not equivalence. The mapping type keeps "related"
 * from being read as "full".
 */
class ControlsRelationManager extends RelationManager
{
    protected static string $relationship = 'controls';

    protected static ?string $recordTitleAttribute = 'title';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('title')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('standard.name')
                    ->label('Framework')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('pivot.mapping_type')
                    ->label('Mapping')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => PracticeMappingType::tryFrom((string) $state)?->getLabel() ?? (string) $state),
                TextColumn::make('pivot.note')
                    ->label('Note')
                    ->wrap(),
            ])
            ->headerActions([
                AttachAction::make()
                    ->label('Map a control')
                    ->preloadRecordSelect()
                    ->form(fn (AttachAction $action): array => [
                        $action->getRecordSelect(),
                        Select::make('mapping_type')
                            ->label('Mapping type')
                            ->options(PracticeMappingType::class)
                            ->required(),
                        Textarea::make('note')
                            ->label('Why this mapping is honest'),
                    ]),
            ])
            ->recordActions([
                DetachAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DetachBulkAction::make(),
                ]),
            ]);
    }
}
