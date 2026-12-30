<?php

namespace App\Filament\Resources;

use App\Enums\UserRole;
use App\Filament\Resources\SecretCheckoutResource\Pages\CreateSecretCheckout;
use App\Filament\Resources\SecretCheckoutResource\Pages\ListSecretCheckouts;
use App\Models\NonHumanIdentity;
use App\Models\SecretCheckout;
use App\Models\User;
use App\Services\Secrets\OpenBaoCheckoutBroker;
use App\Services\Secrets\SecretCheckoutService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/**
 * Manual OpenBao checkouts: request, independent admin approval, and a
 * one-time short-lived path-scoped OpenBao token. Secret values never enter
 * OpenGRC.
 */
class SecretCheckoutResource extends Resource
{
    protected static ?string $model = SecretCheckout::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-lock-closed';

    protected static string|\UnitEnum|null $navigationGroup = 'Access';

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Secret checkouts';

    protected static ?string $modelLabel = 'secret checkout';

    protected static ?string $pluralModelLabel = 'secret checkouts';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Checkout request')
                    ->columns(2)
                    ->schema([
                        Select::make('non_human_identity_id')
                            ->label('Secret identity')
                            ->options(fn (): array => NonHumanIdentity::query()
                                ->whereNotNull('secret_reference')
                                ->where('secret_reference', 'like', 'openbao://%')
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn (NonHumanIdentity $identity): array => [
                                    $identity->getKey() => $identity->name.' — '.$identity->system.' — '.$identity->secret_reference,
                                ])
                                ->all())
                            ->searchable()
                            ->required()
                            ->helperText('Only OpenBao KV paths under opengrc/ are eligible.')
                            ->columnSpanFull(),

                        TextInput::make('token_ttl_minutes')
                            ->label('Token lifetime (minutes)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(max(1, (int) config('services.openbao.checkout_max_ttl_minutes', 15)))
                            ->default(5)
                            ->required(),

                        Textarea::make('reason')
                            ->label('Purpose and justification')
                            ->required()
                            ->minLength(10)
                            ->maxLength(2000)
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['identity', 'requester', 'approver', 'auditEvents']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),

                TextColumn::make('identity.name')
                    ->label('Identity')
                    ->searchable()
                    ->wrap()
                    ->limit(45),

                TextColumn::make('secret_reference')
                    ->label('Secret path')
                    ->fontFamily('mono')
                    ->limit(45)
                    ->toggleable(),

                TextColumn::make('requester.name')
                    ->label('Requester')
                    ->placeholder('—'),

                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        SecretCheckout::STATUS_APPROVED => 'info',
                        SecretCheckout::STATUS_ISSUED => 'success',
                        SecretCheckout::STATUS_DENIED, SecretCheckout::STATUS_REVOKED => 'danger',
                        SecretCheckout::STATUS_EXPIRED => 'gray',
                        default => 'warning',
                    }),

                TextColumn::make('reason')
                    ->label('Reason')
                    ->wrap()
                    ->limit(60),

                TextColumn::make('approver.name')
                    ->label('Approver')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label('Requested')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),

                TextColumn::make('authorization_expires_at')
                    ->label('Auth expires')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('token_expires_at')
                    ->label('Token expires')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('audit_events_count')
                    ->label('Audit events')
                    ->counts('auditEvents')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        SecretCheckout::STATUS_REQUESTED => 'Requested',
                        SecretCheckout::STATUS_APPROVED => 'Approved',
                        SecretCheckout::STATUS_ISSUED => 'Issued',
                        SecretCheckout::STATUS_DENIED => 'Denied',
                        SecretCheckout::STATUS_EXPIRED => 'Expired',
                        SecretCheckout::STATUS_REVOKED => 'Revoked',
                    ]),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (SecretCheckout $record): bool => $record->status === SecretCheckout::STATUS_REQUESTED
                        && self::currentUserIsAdmin()
                        && (int) $record->requested_by !== (int) auth()->id())
                    ->action(function (SecretCheckout $record): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        try {
                            app(SecretCheckoutService::class)->approve($record, $user);
                            Notification::make()->title('Checkout approved')->body('Authorization expires in '.config('services.openbao.checkout_authorization_minutes', 30).' minutes. The requester can now claim a one-time token.')->success()->send();
                        } catch (InvalidArgumentException|LogicException $exception) {
                            Notification::make()->title('Checkout not approved')->body($exception->getMessage())->danger()->send();
                        }
                    }),

                Action::make('deny')
                    ->label('Deny')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (SecretCheckout $record): bool => $record->status === SecretCheckout::STATUS_REQUESTED
                        && self::currentUserIsAdmin()
                        && (int) $record->requested_by !== (int) auth()->id())
                    ->form([
                        Textarea::make('decision_notes')->label('Reason for denial')->rows(2)->required(),
                    ])
                    ->action(function (SecretCheckout $record, array $data): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        try {
                            app(SecretCheckoutService::class)->deny($record, $user, (string) ($data['decision_notes'] ?? ''));
                            Notification::make()->title('Checkout denied')->warning()->send();
                        } catch (InvalidArgumentException|LogicException $exception) {
                            Notification::make()->title('Checkout not denied')->body($exception->getMessage())->danger()->send();
                        }
                    }),

                Action::make('claim')
                    ->label('Claim token')
                    ->icon('heroicon-o-key')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (SecretCheckout $record): bool => $record->isActionable()
                        && (int) $record->requested_by === (int) auth()->id())
                    ->action(function (SecretCheckout $record): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        try {
                            $issued = app(SecretCheckoutService::class)->claim($record, $user);
                            Notification::make()
                                ->title('OpenBao checkout token issued')
                                ->body('Copy this now; it is shown once and cannot be retrieved again. Token: '.$issued['token'].' | Expires: '.$issued['expires_at']->toDateTimeString().' | Path: '.app(OpenBaoCheckoutBroker::class)->targetForReference($record->secret_reference)['data_path'])
                                ->persistent()
                                ->danger()
                                ->send();
                        } catch (InvalidArgumentException|LogicException|\RuntimeException $exception) {
                            Notification::make()->title('Token not issued')->body($exception->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading('No secret checkouts')
            ->emptyStateDescription('Request manual access to an OpenBao secret; an administrator must approve it before a one-time token can be claimed.');
    }

    public static function canCreate(): bool
    {
        return auth()->user() instanceof User && auth()->user()->role->canWrite();
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSecretCheckouts::route('/'),
            'create' => CreateSecretCheckout::route('/create'),
        ];
    }

    private static function currentUserIsAdmin(): bool
    {
        return auth()->user() instanceof User && auth()->user()->role === UserRole::Admin;
    }
}
