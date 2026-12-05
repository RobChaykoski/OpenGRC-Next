<?php

namespace Tests\Feature\Language;

use App\Enums\UserRole;
use App\Filament\Resources\PracticeResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Practice;
use App\Models\User;
use Database\Seeders\PracticeSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PracticeResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_admin_can_open_the_practice_register(): void
    {
        $this->seed(PracticeSeeder::class);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)
            ->get(PracticeResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Practices')
            ->assertSee('Protect employee accounts');
    }

    #[Test]
    public function an_admin_can_open_the_create_and_edit_pages(): void
    {
        $this->seed(PracticeSeeder::class);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $practice = Practice::query()->firstOrFail();

        $this->actingAs($admin)
            ->get(PracticeResource::getUrl('create'))
            ->assertOk();

        $this->actingAs($admin)
            ->get(PracticeResource::getUrl('edit', ['record' => $practice]))
            ->assertOk()
            ->assertSee('Language layers');
    }
}
