<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Endpoint\EndpointAuthorization;
use Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Facades\Socialite;
use Str;

class AuthController extends Controller
{
    public function redirectToProvider($provider)
    {
        return Socialite::driver($provider)->redirect();
    }

    public function handleProviderCallback($provider)
    {

        $socialiteUser = Socialite::driver($provider)->user();

        // Check if auto-provisioning is enabled for the provider
        $autoProvision = setting("auth.{$provider}.auto_provision", false);

        // Find existing user
        $user = User::where('email', $socialiteUser->getEmail())->first();

        if (! $user && ! $autoProvision) {
            // User doesn't exist and auto-provisioning is disabled
            abort(401, 'No account exists for this email address and auto-provisioning is disabled.');
        }

        if (! $user && $autoProvision) {
            // Create new user since auto-provisioning is enabled
            $user = User::create([
                'name' => $socialiteUser->getName(),
                'email' => $socialiteUser->getEmail(),
                'password' => bcrypt(Str::random(16)),
                'email_verified_at' => now(),
                'password_reset_required' => false,
                'role' => UserRole::fromLegacy(setting("auth.{$provider}.role")),
            ]);
        }

        // Authentik groups map only through the endpoint allowlist; unknown
        // groups are ignored and never become capabilities directly.
        if ($provider === 'authentik' && $socialiteUser instanceof AbstractUser) {
            $raw = $socialiteUser->getRaw();
            if (is_array($raw) && array_key_exists('groups', $raw)) {
                $groups = is_array($raw['groups'])
                    ? $raw['groups']
                    : (is_string($raw['groups']) ? explode(',', $raw['groups']) : []);
                $mapped = app(EndpointAuthorization::class)->mapGroups($groups);
                if ($user->job_functions !== $mapped) {
                    $user->forceFill(['job_functions' => $mapped])->save();
                }
            }
        }

        // Log the user in
        Auth::login($user);
        $user->updateLastActivity();

        // Redirect to the dashboard
        return redirect()->to('/app');
    }
}
