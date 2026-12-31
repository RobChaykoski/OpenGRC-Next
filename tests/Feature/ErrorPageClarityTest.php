<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

class ErrorPageClarityTest extends TestCase
{
    #[Test]
    public function a_401_page_shows_the_specific_reason_and_sign_in_action(): void
    {
        config(['app.debug' => false]);
        Route::get('/_test/auth-error', fn () => abort(401, 'No account exists for this email address and auto-provisioning is disabled.'));

        $this->get('/_test/auth-error')
            ->assertStatus(401)
            ->assertSee('No account exists for this email address and auto-provisioning is disabled.')
            ->assertSee(__('errors.401.help'))
            ->assertSee(__('errors.401.action'))
            ->assertSee('/app/login', false);
    }

    #[Test]
    public function a_403_page_shows_the_specific_reason_and_next_step(): void
    {
        config(['app.debug' => false]);
        Route::get('/_test/forbidden-error', fn () => abort(403, __('access-rules.denied')));

        $this->get('/_test/forbidden-error')
            ->assertStatus(403)
            ->assertSee(__('access-rules.denied'))
            ->assertSee(__('errors.403.help'));
    }

    #[Test]
    public function error_pages_fall_back_to_clear_text_and_hide_internal_details(): void
    {
        config(['app.debug' => false]);
        Route::get('/_test/internal-error', fn () => abort(403, 'SQLSTATE[42S22] vendor/laravel/framework/src/Foo.php #0 /var/www/html'));

        $this->get('/_test/internal-error')
            ->assertStatus(403)
            ->assertSee(__('errors.403.fallback'))
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('vendor/laravel')
            ->assertDontSee('/var/www');
    }

    #[Test]
    public function empty_exception_messages_use_the_curated_fallback(): void
    {
        config(['app.debug' => false]);

        $html = view('errors.403', [
            'exception' => new AccessDeniedHttpException(''),
        ])->render();

        $this->assertStringContainsString(__('errors.403.fallback'), $html);
        $this->assertStringContainsString(__('errors.403.help'), $html);
    }

    #[Test]
    public function sso_failure_messages_explain_the_next_step(): void
    {
        $this->assertStringContainsString(
            'No OpenGRC account is linked to this Authentik identity',
            __('filament-socialite::auth.registration-not-enabled')
        );
        $this->assertStringContainsString(
            'verified email',
            __('filament-socialite::auth.user-not-allowed')
        );
        $this->assertStringContainsString(
            'Authentik sign-in could not be completed',
            __('filament-socialite::auth.login-failed')
        );
        $this->assertStringNotContainsString(
            'Registration of a new user is not allowed',
            __('filament-socialite::auth.registration-not-enabled')
        );
    }
}
