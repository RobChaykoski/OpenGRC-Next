<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Illuminate\Contracts\Support\Htmlable;

class Login extends \Filament\Auth\Pages\Login
{
    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        return __('story.login.subheading');
    }

    public function authenticate(): ?LoginResponse
    {
        $result = parent::authenticate();

        // Update last activity after successful login
        auth()->user()?->updateLastActivity();

        return $result;
    }
}
