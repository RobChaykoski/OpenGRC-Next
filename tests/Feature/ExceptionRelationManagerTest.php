<?php

namespace Tests\Feature;

use App\Enums\ExceptionStatus;
use App\Enums\UserRole;
use App\Filament\Resources\ControlResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Control;
use App\Models\ExceptionRecord;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExceptionRelationManagerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function a_control_shows_its_exception_relation_to_a_reader(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $control = Control::factory()->create(['title' => 'Account management']);

        $this->actingAs($viewer)
            ->get(ControlResource::getUrl('view', ['record' => $control]))
            ->assertOk()
            ->assertSee('Control Exceptions')
            ->assertDontSee('Add Exception');
    }

    #[Test]
    public function an_editor_can_add_an_exception_on_a_control(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $control = Control::factory()->create(['title' => 'Account management', 'code' => 'AC-2']);

        $this->assertTrue($editor->can('create', ExceptionRecord::class));

        $this->actingAs($editor)
            ->get(ControlResource::getUrl('view', ['record' => $control]))
            ->assertOk()
            ->assertSee('Control Exceptions');
    }

    #[Test]
    public function a_viewer_cannot_create_an_exception(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->assertFalse($viewer->can('create', ExceptionRecord::class));
        $this->assertTrue($viewer->can('viewAny', ExceptionRecord::class));
    }

    #[Test]
    public function an_exception_created_on_a_control_is_scoped_to_that_control(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $requester = User::factory()->create();
        $control = Control::factory()->create(['title' => 'Account management', 'code' => 'AC-2']);

        $this->actingAs($editor);

        $exception = $control->exceptions()->create([
            'name' => 'Shared admin account',
            'justification' => 'The appliance has no individual accounts.',
            'risk_assessment' => 'Shared credentials increase the blast radius.',
            'status' => ExceptionStatus::Pending,
            'requested_by' => $requester->id,
            'requested_date' => today()->toDateString(),
        ]);

        $this->assertSame(Control::class, $exception->subject_type);
        $this->assertSame($control->id, (int) $exception->subject_id);
        $this->assertNull($exception->policy_id);
        $this->assertTrue($control->exceptions()->whereKey($exception->id)->exists());
    }
}
