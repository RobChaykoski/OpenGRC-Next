<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Services\Auth\LoginRiskService;
use App\Services\Auth\StepUpCodeService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Jeffgreco13\FilamentBreezy\BreezyCore;
use Jeffgreco13\FilamentBreezy\Pages\TwoFactorPage;
use Livewire\Features\SupportRedirects\Redirector;

class TwoFactorChallenge extends TwoFactorPage
{
    public bool $stepUpDeliveryFailed = false;

    public function getTitle(): string
    {
        return $this->usingRecoveryCode
            ? __('filament-breezy::default.two_factor.recovery.heading')
            : __('auth.two_factor.step_up_title');
    }

    public function getSubheading(): string
    {
        if ($this->usingRecoveryCode) {
            return __('filament-breezy::default.two_factor.recovery.description');
        }

        return $this->stepUpDeliveryFailed
            ? __('auth.two_factor.step_up_send_failed')
            : __('auth.two_factor.step_up_body');
    }

    public function mount()
    {
        if (! Filament::auth()->check()) {
            return redirect()->to(Filament::getLoginUrl());
        }

        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return redirect()->to(Filament::getLoginUrl());
        }

        if ($user->hasValidTwoFactorSession()) {
            return redirect()->to(Filament::getHomeUrl());
        }

        if (! $user->hasConfirmedTwoFactor()) {
            return redirect()->to(Filament::getHomeUrl());
        }

        $risk = app(LoginRiskService::class);

        if ($risk->canSkipSecondFactor(request(), $user)) {
            $user->setTwoFactorSession();
            $risk->clearFailures(request(), $user);

            Log::info('auth.second_factor_trusted_lan_bypass', [
                'user_id' => $user->getKey(),
            ]);

            return redirect()->to($this->getRedirectUrl());
        }

        $reasons = $risk->riskReasons(request(), $user);
        $sent = app(StepUpCodeService::class)->send($user, $reasons);

        $this->stepUpDeliveryFailed = ! $sent['ok'];

        Log::info('auth.second_factor_step_up_required', [
            'user_id' => $user->getKey(),
            'reasons' => $reasons,
            'delivered' => $sent['ok'],
        ]);
    }

    public function sendNewCode(): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return;
        }

        $reasons = app(LoginRiskService::class)->riskReasons(request(), $user);
        $result = app(StepUpCodeService::class)->send($user, $reasons, force: true);

        if ($result['ok']) {
            $this->stepUpDeliveryFailed = false;
            $this->resetErrorBag('data.code');

            Notification::make()
                ->title(__('auth.two_factor.code_sent_title'))
                ->body(__('auth.two_factor.code_sent_body'))
                ->success()
                ->send();

            return;
        }

        if ($result['throttled']) {
            $this->addError('data.code', __('auth.two_factor.resend_wait', [
                'seconds' => max(1, (int) $result['retry_after']),
            ]));

            return;
        }

        $this->stepUpDeliveryFailed = true;

        Notification::make()
            ->title(__('auth.two_factor.code_failed_title'))
            ->body(__('auth.two_factor.code_failed_body'))
            ->danger()
            ->send();
    }

    public function toggleRecoveryCode(): void
    {
        $this->resetErrorBag('data.code');
        $this->data['code'] = null;
        $this->usingRecoveryCode = ! $this->usingRecoveryCode;
    }

    protected function getFormSchema(): array
    {
        $links = $this->usingRecoveryCode
            ? '<x-filament::link href="#" wire:click.prevent="toggleRecoveryCode()">'.e(__('auth.two_factor.use_code')).'</x-filament::link>'
            : '<x-filament::link href="#" wire:click.prevent="toggleRecoveryCode()">'.e(__('filament-breezy::default.two_factor.recovery_code_link')).'</x-filament::link>'
                .'<span class="mx-2 text-gray-400" aria-hidden="true">·</span>'
                .'<x-filament::link href="#" wire:click.prevent="sendNewCode()">'.e(__('auth.two_factor.send_new_code')).'</x-filament::link>';

        return [
            TextInput::make('code')
                ->label($this->usingRecoveryCode
                    ? __('filament-breezy::default.fields.2fa_recovery_code')
                    : __('auth.two_factor.code_label'))
                ->placeholder($this->usingRecoveryCode
                    ? __('filament-breezy::default.two_factor.recovery_code_placeholder')
                    : __('auth.two_factor.code_placeholder'))
                ->hint(new HtmlString(Blade::render($links)))
                ->required()
                ->extraInputAttributes([
                    'class' => 'text-center',
                    'autocomplete' => $this->usingRecoveryCode ? 'off' : 'one-time-code',
                    'inputmode' => $this->usingRecoveryCode ? 'text' : 'numeric',
                ])
                ->autofocus()
                ->suffixAction(
                    Action::make('cancel')
                        ->toolTip(__('filament-breezy::default.cancel'))
                        ->icon('heroicon-o-x-circle')
                        ->action(function () {
                            Filament::auth()->logout();
                            $this->mount();
                        })
                ),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components($this->getFormSchema())
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('authenticate')
                    ->footer([
                        Actions::make($this->getFormActions())
                            ->fullWidth($this->hasFullWidthFormActions())
                            ->key('form-actions'),
                    ]),
            ]);
    }

    protected function hasValidCode(): bool
    {
        if ($this->usingRecoveryCode) {
            return parent::hasValidCode();
        }

        $code = trim((string) $this->code);

        if ($code === '') {
            return false;
        }

        $user = Filament::auth()->user();

        if ($user instanceof User && app(StepUpCodeService::class)->verify($user, $code)) {
            return true;
        }

        /** @var BreezyCore $breezy */
        $breezy = filament('filament-breezy');

        return $breezy->verify(code: $code);
    }

    public function authenticate(): RedirectResponse|Redirector|null
    {
        $result = parent::authenticate();

        if ($result !== null && Filament::auth()->check()) {
            $user = Filament::auth()->user();

            if ($user instanceof User) {
                app(LoginRiskService::class)->clearFailures(request(), $user);

                Log::info('auth.second_factor_verified', [
                    'user_id' => $user->getKey(),
                ]);
            }
        }

        return $result;
    }
}
