<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Admin\Resources\UserResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UserActivityPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_admin_can_open_a_users_activity_page(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $target = User::factory()->create(['role' => UserRole::Editor]);

        activity()
            ->causedBy($target)
            ->performedOn($target)
            ->event('updated')
            ->log('Updated a control');

        // Subjectless auth events are valid causer activities too.
        activity()
            ->causedBy($target)
            ->event('login')
            ->log('Logged in');

        $this->actingAs($admin)
            ->get(UserResource::getUrl('activities', ['record' => $target]))
            ->assertOk();
    }

    #[Test]
    public function editors_and_viewers_cannot_open_user_activity_pages(): void
    {
        $target = User::factory()->create(['role' => UserRole::Editor]);

        foreach ([UserRole::Editor, UserRole::Viewer] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->get(UserResource::getUrl('activities', ['record' => $target]))
                ->assertForbidden();
        }
    }
}
