<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\RiskResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Risk;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RiskActivityPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_admin_can_open_a_risks_activity_page(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $risk = Risk::factory()->create();

        $this->actingAs($admin)
            ->get(RiskResource::getUrl('activities', ['record' => $risk]))
            ->assertOk();
    }
}
