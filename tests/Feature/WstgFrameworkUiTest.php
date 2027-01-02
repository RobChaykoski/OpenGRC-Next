<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\ControlResource;
use App\Filament\Resources\StandardResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Control;
use App\Models\Standard;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WstgFrameworkUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_admin_can_open_the_imported_wstg_standard_and_a_control_page(): void
    {
        $this->artisan('opengrc:catalog:sync')->assertSuccessful();
        $this->artisan('opengrc:framework-import', ['code' => 'OWASP-WSTG-v42'])->assertSuccessful();
        $this->artisan('opengrc:catalog:link')->assertSuccessful();

        $standard = Standard::where('code', 'OWASP-WSTG-v42')->firstOrFail();
        $control = Control::where('standard_id', $standard->getKey())
            ->where('code', 'WSTG-CRYP-01')
            ->firstOrFail();

        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)
            ->get(StandardResource::getUrl('view', ['record' => $standard]))
            ->assertOk()
            ->assertSee('OWASP-WSTG-v42')
            ->assertSee('OWASP Web Security Testing Guide v4.2');

        $this->actingAs($admin)
            ->get(ControlResource::getUrl('view', ['record' => $control]))
            ->assertOk()
            ->assertSee('WSTG-CRYP-01')
            ->assertSee('Testing for Weak Transport Layer Security')
            ->assertSee('CTRL-CRYPTO-001');
    }
}
