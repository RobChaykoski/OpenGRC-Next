<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Auth\TwoFactorChallenge;
use App\Models\User;
use App\Services\Auth\LoginRiskService;
use App\Services\Auth\StepUpCodeService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrustedLanSecondFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));

        config([
            'auth_security.trusted_lan.enabled' => true,
            'auth_security.trusted_lan.cidrs' => ['127.0.0.0/8', '::1/128', '172.16.16.0/24'],
            'auth_security.risk.failed_login_threshold' => 3,
            'auth_security.risk.failed_login_window_seconds' => 600,
            'auth_security.step_up.code_ttl_seconds' => 300,
            'auth_security.step_up.resend_seconds' => 30,
            'auth_security.step_up.max_attempts' => 5,
            'auth_security.step_up.notify_url' => 'http://notify.test',
            'auth_security.step_up.notify_topic' => 'koski-alerts',
            'auth_security.step_up.notify_token' => 'test-publisher-token',
            'auth_security.step_up.notify_timeout_seconds' => 2,
        ]);

        Http::fake([
            'http://notify.test/*' => Http::response('ok', 200),
        ]);
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);

        parent::tearDown();
    }

    #[Test]
    public function a_trusted_lan_sign_in_skips_the_authenticator_challenge(): void
    {
        $user = $this->adminWithConfirmedTwoFactor();

        $response = $this
            ->withServerVariables(['REMOTE_ADDR' => '172.16.16.29'])
            ->actingAs($user)
            ->get('/app/two-factor-authentication');

        $response->assertRedirect();
        $this->assertStringContainsString('/app', (string) $response->headers->get('Location'));

        $user->refresh()->unsetRelation('breezySession');
        $this->assertTrue($user->hasValidTwoFactorSession());
        $this->assertNotNull($user->mfa_verified_at);
        Http::assertNothingSent();
    }

    #[Test]
    public function an_external_sign_in_requires_a_notification_code(): void
    {
        $user = $this->adminWithConfirmedTwoFactor();

        $response = $this
            ->withServerVariables([
                'REMOTE_ADDR' => '172.16.16.11',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
                'HTTP_X_REAL_IP' => '203.0.113.50',
            ])
            ->actingAs($user)
            ->get('/app/two-factor-authentication');

        $response->assertOk();
        $response->assertSee(__('auth.two_factor.step_up_title'));
        $response->assertSee(__('auth.two_factor.step_up_body'));

        Http::assertSent(function ($request) {
            return $request->url() === 'http://notify.test/koski-alerts'
                && $request->hasHeader('Authorization', 'Bearer test-publisher-token')
                && preg_match('/\b\d{6}\b/', $request->body()) === 1;
        });

        $code = $this->lastSentCode();
        $service = app(StepUpCodeService::class);

        $this->assertFalse($service->verify($user, '000000'));
        $this->assertTrue($service->verify($user, $code));
        $this->assertFalse($service->verify($user, $code), 'A step-up code must be single use.');
    }

    #[Test]
    public function recent_failed_logins_force_step_up_even_on_the_lan(): void
    {
        $user = $this->adminWithConfirmedTwoFactor();

        $request = Request::create('/app/login', 'POST', [], [], [], [
            'REMOTE_ADDR' => '172.16.16.29',
        ]);
        $risk = app(LoginRiskService::class);

        for ($i = 0; $i < 3; $i++) {
            $risk->recordFailedLogin($request, $user->email, $user);
        }

        $response = $this
            ->withServerVariables(['REMOTE_ADDR' => '172.16.16.29'])
            ->actingAs($user)
            ->get('/app/two-factor-authentication');

        $response->assertOk();
        $response->assertSee(__('auth.two_factor.step_up_title'));
        Http::assertSent(fn ($request) => preg_match('/\b\d{6}\b/', $request->body()) === 1);
    }

    #[Test]
    public function a_risk_sign_in_accepts_the_notification_code(): void
    {
        config(['auth_security.trusted_lan.enabled' => false]);

        $user = $this->adminWithConfirmedTwoFactor();

        $this->actingAs($user);

        Livewire::test(TwoFactorChallenge::class);

        $code = $this->lastSentCode();

        Livewire::test(TwoFactorChallenge::class)
            ->set('data.code', $code)
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $user->refresh()->unsetRelation('breezySession');
        $this->assertTrue($user->hasValidTwoFactorSession());
        $this->assertNotNull($user->mfa_verified_at);
    }

    #[Test]
    public function a_spoofed_forwarded_header_cannot_make_an_external_request_local(): void
    {
        $risk = app(LoginRiskService::class);

        $spoofed = Request::create('/app/two-factor-authentication', 'GET', [], [], [], [
            'REMOTE_ADDR' => '172.16.16.11',
            'HTTP_X_FORWARDED_FOR' => '172.16.16.29, 203.0.113.50',
            'HTTP_X_REAL_IP' => '203.0.113.50',
        ]);

        $this->assertFalse($risk->isTrustedLanRequest($spoofed));

        $local = Request::create('/app/two-factor-authentication', 'GET', [], [], [], [
            'REMOTE_ADDR' => '172.16.16.11',
            'HTTP_X_FORWARDED_FOR' => '172.16.16.29',
            'HTTP_X_REAL_IP' => '172.16.16.29',
        ]);

        $this->assertTrue($risk->isTrustedLanRequest($local));
    }

    #[Test]
    public function a_non_lan_request_without_a_configured_publisher_fails_closed_to_the_authenticator(): void
    {
        config([
            'auth_security.step_up.notify_url' => '',
            'auth_security.step_up.notify_token' => '',
            'mail.default' => 'log',
        ]);

        $user = $this->adminWithConfirmedTwoFactor();

        $response = $this
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->actingAs($user)
            ->get('/app/two-factor-authentication');

        $response->assertOk();
        $response->assertSee(__('auth.two_factor.step_up_send_failed'));
        Http::assertNothingSent();

        $user->refresh()->unsetRelation('breezySession');
        $this->assertFalse($user->hasValidTwoFactorSession());
    }

    protected function adminWithConfirmedTwoFactor(): User
    {
        $user = User::factory()->create(['role' => UserRole::Admin]);

        $user->enableTwoFactorAuthentication();
        $user->confirmTwoFactorAuthentication();
        $user->unsetRelation('breezySession');

        // Simulate a fresh browser login, before the 2FA challenge has been met.
        session()->forget('breezy_session_id');

        return $user;
    }

    protected function lastSentCode(): string
    {
        $recorded = Http::recorded();
        $request = $recorded[count($recorded) - 1][0];

        preg_match('/\b(\d{6})\b/', $request->body(), $matches);

        return $matches[1];
    }
}
