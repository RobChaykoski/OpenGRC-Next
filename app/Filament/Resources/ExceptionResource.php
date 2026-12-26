<?php

namespace App\Filament\Resources;

use App\Enums\ExceptionStatus;
use App\Filament\Resources\ExceptionResource\Pages\ListExceptions;
use App\Filament\Resources\ExceptionResource\Pages\ViewException;
use App\Models\ExceptionRecord;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Global exception register.
 *
 * Exceptions are requested on the requirement they waive: a policy, control,
 * vendor, asset or risk. This resource is the cross-register view an approver,
 * auditor or programme lead needs: subject, status, expiry and compensating
 * controls in one place. It is deliberately read-only; creating or editing an
 * exception stays on the subject.
 */
class ExceptionResource extends Resource
{
    protected static ?string $model = ExceptionRecord::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-exclamation';

    protected static string|\UnitEnum|null $navigationGroup = 'Governance';

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Exceptions';

    protected static ?string $modelLabel = 'Exception';

    protected static ?string $pluralModelLabel = 'Exceptions';

    protected static ?string $recordTitleAttribute = 'name';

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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'subject',
                'requester',
                'approver',
            ]))
            ->defaultSort('expiration_date')
            ->columns([
                TextColumn::make('name')
                    ->label('Exception')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->limit(60),

                TextColumn::make('subject_label')
                    ->label('Applies to')
                    ->state(fn (ExceptionRecord $record): string => $record->subjectLabel())
                    ->description(fn (ExceptionRecord $record): string => $record->subjectTypeLabel())
                    ->wrap()
                    ->limit(50),

                TextColumn::make('status')
                    ->badge()
                    ->sortable(),

                TextColumn::make('expiry')
                    ->label('Expiry')
                    ->getStateUsing(fn (ExceptionRecord $record): string => self::expiryLabel($record))
                    ->badge()
                    ->color(fn (ExceptionRecord $record): string => self::expiryColor($record)),

                TextColumn::make('effective_date')
                    ->label('Effective')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('expiration_date')
                    ->label('Expires')
                    ->date()
                    ->sortable()
                    ->placeholder('No expiration'),

                TextColumn::make('requester.name')
                    ->label('Requested by')
                    ->formatStateUsing(fn (ExceptionRecord $record): string => $record->requester?->displayName() ?? '—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('approver.name')
                    ->label('Approved by')
                    ->formatStateUsing(fn (ExceptionRecord $record): string => $record->approver?->displayName() ?? '—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(ExceptionStatus::class),

                SelectFilter::make('subject_type')
                    ->label('Scope')
                    ->options([
                        'App\\Models\\Policy' => 'Policy',
                        'App\\Models\\Control' => 'Control',
                        'App\\Models\\Vendor' => 'Vendor',
                        'App\\Models\\Asset' => 'Asset',
                        'App\\Models\\Risk' => 'Risk',
                    ]),

                SelectFilter::make('expiry')
                    ->label('Expiry')
                    ->options([
                        'expiring' => 'Expiring in 30 days',
                        'expired' => 'Expired',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'expiring' => $query
                                ->where('status', ExceptionStatus::Approved)
                                ->whereBetween('expiration_date', [today(), today()->addDays(30)]),
                            'expired' => $query
                                ->where('expiration_date', '<', today()),
                            default => $query,
                        };
                    }),

                TrashedFilter::make(),
            ])
            ->emptyStateHeading('No exceptions')
            ->emptyStateDescription('Exceptions appear here after they are requested on a policy, control, vendor, asset or risk.');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Exception')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')
                            ->label('Exception')
                            ->columnSpanFull(),

                        TextEntry::make('subject_label')
                            ->label('Applies to')
                            ->state(fn (ExceptionRecord $record): string => $record->subjectLabel()),

                        TextEntry::make('subject_type_label')
                            ->label('Scope')
                            ->state(fn (ExceptionRecord $record): string => $record->subjectTypeLabel()),

                        TextEntry::make('status')
                            ->badge(),

                        TextEntry::make('expiry')
                            ->label('Expiry')
                            ->state(fn (ExceptionRecord $record): string => self::expiryLabel($record))
                            ->badge()
                            ->color(fn (ExceptionRecord $record): string => self::expiryColor($record)),

                        TextEntry::make('requested_date')
                            ->label('Requested')
                            ->date()
                            ->placeholder('—'),

                        TextEntry::make('effective_date')
                            ->label('Effective')
                            ->date()
                            ->placeholder('—'),

                        TextEntry::make('expiration_date')
                            ->label('Expires')
                            ->date()
                            ->placeholder('No expiration'),

                        TextEntry::make('requester.name')
                            ->label('Requested by')
                            ->state(fn (ExceptionRecord $record): string => $record->requester?->displayName() ?? '—'),

                        TextEntry::make('approver.name')
                            ->label('Approved by')
                            ->state(fn (ExceptionRecord $record): string => $record->approver?->displayName() ?? '—'),
                    ]),

                Section::make('Justification and risk')
                    ->schema([
                        TextEntry::make('description')
                            ->label('Description')
                            ->placeholder('—')
                            ->columnSpanFull(),

                        TextEntry::make('justification')
                            ->label('Business justification')
                            ->placeholder('—')
                            ->columnSpanFull(),

                        TextEntry::make('risk_assessment')
                            ->label('Risk assessment')
                            ->placeholder('—')
                            ->columnSpanFull(),

                        TextEntry::make('compensating_controls')
                            ->label('Compensating controls')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),

                Section::make('Audit')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('created_at')
                            ->label('Created')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('updated_at')
                            ->label('Updated')
                            ->dateTime()
                            ->placeholder('—'),

                        TextEntry::make('creator.name')
                            ->label('Created by')
                            ->placeholder('—'),

                        TextEntry::make('updater.name')
                            ->label('Updated by')
                            ->placeholder('—'),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExceptions::route('/'),
            'view' => ViewException::route('/{record}'),
        ];
    }

    public static function expiryLabel(ExceptionRecord $exception): string
    {
        if ($exception->expiration_date === null) {
            return 'No expiry';
        }

        if ($exception->expiration_date->lt(today())) {
            return 'Expired';
        }

        $days = (int) today()->diffInDays($exception->expiration_date);

        return $days === 0 ? 'Expires today' : "Expires in {$days} day(s)";
    }

    public static function expiryColor(ExceptionRecord $exception): string
    {
        if ($exception->expiration_date === null) {
            return 'gray';
        }

        if ($exception->expiration_date->lt(today())) {
            return 'danger';
        }

        $days = (int) today()->diffInDays($exception->expiration_date);

        return $days <= 30 ? 'warning' : 'success';
    }
}
