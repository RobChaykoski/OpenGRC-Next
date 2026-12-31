<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use Jeffgreco13\FilamentBreezy\Pages\MyProfilePage;

class MyProfile extends MyProfilePage
{
    protected string $view = 'filament.pages.auth.my-profile';

    public function requiresTwoFactorEnrolment(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $user->isAdmin()
            && ! $user->hasConfirmedTwoFactor();
    }
}
