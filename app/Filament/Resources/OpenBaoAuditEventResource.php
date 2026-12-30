<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OpenBaoAuditEventResource\Pages\ListOpenBaoAuditEvents;
use App\Models\OpenBaoAuditEvent;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Metadata-only OpenBao audit events ingested from the CT111 shipper.
 */
class OpenBaoAuditEventResource extends Resource
{
    protected static ?string $model = OpenBaoAuditEvent::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-magnifying-glass';

    protected static string|\UnitEnum|null $navigationGroup = 'Access';

    protected static ?int $navigationSort = 91;

    protected static ?string $navigationLabel = 'OpenBao checkouts';

    protected static ?string $modelLabel = 'OpenBao checkout event';

    protected static ?string $pluralModelLabel = 'OpenBao checkout events';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('checkout'))
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('When')
                    ->dateTime('M j, Y H:i:s')
                    ->sortable(),

                TextColumn::make('path')
                    ->label('Secret path')
                    ->fontFamily('mono')
                    ->searchable()
                    ->limit(55)
                    ->wrap(),

                TextColumn::make('operation')
                    ->label('Operation')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'read' ? 'info' : 'warning'),

                TextColumn::make('actor_class')
                    ->label('Actor')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        OpenBaoAuditEvent::ACTOR_MANUAL_AUTHORIZED => 'Authorized manual checkout',
                        OpenBaoAuditEvent::ACTOR_MANUAL_UNAPPROVED => 'Unapproved manual access',
                        OpenBaoAuditEvent::ACTOR_BREAK_GLASS => 'Break-glass / root',
                        OpenBaoAuditEvent::ACTOR_SERVICE => 'Machine consumer',
                        default => 'Unknown',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        OpenBaoAuditEvent::ACTOR_SERVICE => 'gray',
                        OpenBaoAuditEvent::ACTOR_MANUAL_AUTHORIZED => 'success',
                        OpenBaoAuditEvent::ACTOR_MANUAL_UNAPPROVED, OpenBaoAuditEvent::ACTOR_BREAK_GLASS => 'danger',
                        default => 'warning',
                    }),

                IconColumn::make('allowed')
                    ->label('Allowed')
                    ->boolean(),

                TextColumn::make('token_display_name')
                    ->label('Token')
                    ->placeholder('—')
                    ->limit(35)
                    ->toggleable(),

                TextColumn::make('token_policies')
                    ->label('Policies')
                    ->formatStateUsing(fn ($state): string => implode(', ', (array) $state))
                    ->limit(55)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('remote_address')
                    ->label('Remote address')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('checkout.id')
                    ->label('Checkout')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('event_sha256')
                    ->label('Checksum')
                    ->fontFamily('mono')
                    ->limit(12)
                    ->tooltip(fn (OpenBaoAuditEvent $record): string => $record->event_sha256)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('actor_class')
                    ->label('Actor class')
                    ->options([
                        OpenBaoAuditEvent::ACTOR_SERVICE => 'Machine consumer',
                        OpenBaoAuditEvent::ACTOR_MANUAL_AUTHORIZED => 'Authorized manual checkout',
                        OpenBaoAuditEvent::ACTOR_MANUAL_UNAPPROVED => 'Unapproved manual access',
                        OpenBaoAuditEvent::ACTOR_BREAK_GLASS => 'Break-glass / root',
                    ]),

                SelectFilter::make('operation')
                    ->options([
                        'read' => 'Read',
                        'create' => 'Create',
                        'update' => 'Update',
                        'delete' => 'Delete',
                        'patch' => 'Patch',
                    ]),
            ])
            ->emptyStateHeading('No OpenBao audit events')
            ->emptyStateDescription('The CT111 OpenBao audit shipper has not delivered metadata-only checkout events yet.');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOpenBaoAuditEvents::route('/'),
        ];
    }
}
