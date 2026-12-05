<?php

namespace App\Services\Auth;

use SocialiteProviders\Authentik\Provider as BaseProvider;

/**
 * Authentik OIDC with the smallest scope set the login needs.
 *
 * The package default also asks for goauthentik.io/api. OpenGRC only calls
 * /application/o/userinfo/, so the API scope is unnecessary blast radius.
 */
class AuthentikProvider extends BaseProvider
{
    protected $scopes = ['openid', 'profile', 'email'];
}
