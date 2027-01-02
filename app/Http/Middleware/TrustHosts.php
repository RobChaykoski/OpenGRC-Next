<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustHosts as Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class TrustHosts extends Middleware
{
    /**
     * Get the host patterns that should be trusted.
     *
     * A container or developer machine is commonly reached by either
     * `localhost` or `127.0.0.1`. Trusting only the host inside APP_URL made
     * the other loopback name fail with a bare 400. The aliases are added
     * only when the application URL is already loopback, so a deployment on a
     * real hostname keeps host-header validation unchanged.
     *
     * @return array<int, string|null>
     */
    public function handle(Request $request, $next)
    {
        if ($request->getHost() === 'opengrc.ztna.swocts.com') {
            // Octelium public HTTPS host: keep OAuth callback and generated URLs on this host.
            config(['services.authentik.redirect' => 'https://opengrc.ztna.swocts.com/app/oauth/callback/authentik']);
            URL::forceScheme('https');
        }

        return parent::handle($request, $next);
    }

    public function hosts(): array
    {
        $hosts = [
            $this->allSubdomainsOfApplicationUrl(),
            '^opengrc\.ztna\.swocts\.com$',
        ];

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (in_array($appHost, ['localhost', '127.0.0.1', '::1'], true)) {
            $hosts[] = 'localhost';
            $hosts[] = '127.0.0.1';
            $hosts[] = '\[::1\]';
        }

        return $hosts;
    }
}
