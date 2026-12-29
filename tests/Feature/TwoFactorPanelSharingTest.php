<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TwoFactorPanelSharingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    #[Test]
    public function app_and_admin_share_one_two_factor_session(): void
    {
        foreach (['app', 'admin'] as $panelId) {
            $plugin = Filament::getPanel($panelId)->getPlugin('filament-breezy');
            $this->assertFalse($plugin->scopeTwoFactorAuthenticationToPanel());
        }

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $admin->breezySessions()->create([
            'panel_id' => 'app',
            'two_factor_secret' => 'shared-test-secret',
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
        ]);

        foreach (['app', 'admin'] as $panelId) {
            Filament::setCurrentPanel(Filament::getPanel($panelId));
            $admin->unsetRelation('breezySession');
            $this->assertTrue($admin->hasConfirmedTwoFactor(), "2FA was not shared in the {$panelId} panel.");
        }
    }

    #[Test]
    public function all_login_pages_carry_swocts_branding_and_homepage_link(): void
    {
        foreach (['/app/login', '/admin/login', '/portal/login'] as $path) {
            $this->followingRedirects()
                ->get($path)
                ->assertOk()
                ->assertSee('SWOCTS')
                ->assertSee(__('swocts.auth.tagline'))
                ->assertSee(__('swocts.auth.open_homepage'))
                ->assertSee('css/swocts-auth.css', false);
        }
    }
}
