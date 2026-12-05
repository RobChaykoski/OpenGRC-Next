<?php

namespace Tests\Feature\Auth;

use App\Services\Auth\AuthentikIdentityPolicy;
use App\Services\Auth\AuthentikProvider;
use Laravel\Socialite\Two\User;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

class AuthentikIdentityPolicyTest extends TestCase
{
    #[Test]
    public function a_verified_email_is_allowed(): void
    {
        $this->assertTrue($this->policy()->allows($this->user('person@example.com', true)));
    }

    #[Test]
    public function an_unverified_email_is_refused(): void
    {
        $this->assertFalse($this->policy()->allows($this->user('person@example.com', false)));
    }

    #[Test]
    public function a_missing_verification_claim_is_refused(): void
    {
        $this->assertFalse($this->policy()->allows($this->user('person@example.com')));
    }

    #[Test]
    public function a_string_boolean_claim_is_understood(): void
    {
        $this->assertTrue($this->policy()->allows($this->user('person@example.com', 'true')));
        $this->assertFalse($this->policy()->allows($this->user('person@example.com', 'false')));
    }

    #[Test]
    public function an_empty_email_is_refused(): void
    {
        $this->assertFalse($this->policy()->allows($this->user(null, true)));
    }

    #[Test]
    public function the_check_can_be_disabled_explicitly(): void
    {
        config(['services.authentik.require_verified_email' => false]);

        $this->assertTrue($this->policy()->allows($this->user('person@example.com', false)));
    }

    #[Test]
    public function the_authentik_provider_requests_only_the_login_scopes(): void
    {
        $provider = new AuthentikProvider(
            app('request'),
            'client-id',
            'client-secret',
            'http://localhost/app/oauth/callback/authentik',
        );

        $property = (new ReflectionClass($provider))->getProperty('scopes');
        $property->setAccessible(true);

        $scopes = $property->getValue($provider);

        $this->assertSame(['openid', 'profile', 'email'], $scopes);
        $this->assertNotContains('goauthentik.io/api', $scopes);
    }

    private function policy(): AuthentikIdentityPolicy
    {
        return app(AuthentikIdentityPolicy::class);
    }

    private function user(?string $email, mixed $verified = null): User
    {
        $raw = $verified !== null ? ['email_verified' => $verified] : [];

        return (new User)
            ->map(['email' => $email])
            ->setRaw($raw);
    }
}
