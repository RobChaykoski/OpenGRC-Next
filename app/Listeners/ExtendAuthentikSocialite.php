<?php

namespace App\Listeners;

use App\Services\Auth\AuthentikProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

/**
 * Register OpenGRC's narrowed Authentik provider instead of the package one.
 */
class ExtendAuthentikSocialite
{
    public function handle(SocialiteWasCalled $event): void
    {
        $event->extendSocialite('authentik', AuthentikProvider::class);
    }
}
