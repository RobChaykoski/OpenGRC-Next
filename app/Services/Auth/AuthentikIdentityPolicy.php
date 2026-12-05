<?php

namespace App\Services\Auth;

use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;

/**
 * Decide whether an Authentik identity may be linked to an existing account.
 *
 * The first link is made by email, so the email must be present and, by
 * default, verified. A deployment whose IdP cannot return email_verified can
 * opt out explicitly with AUTHENTIK_REQUIRE_VERIFIED_EMAIL=false.
 */
final class AuthentikIdentityPolicy
{
    public function allows(SocialiteUserContract $user): bool
    {
        if (blank($user->getEmail())) {
            return false;
        }

        if (! (bool) config('services.authentik.require_verified_email', true)) {
            return true;
        }

        if (! $user instanceof AbstractUser) {
            return false;
        }

        $value = $user->getRaw()['email_verified'] ?? false;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
