<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\ExceptionResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Asset;
use App\Models\Control;
use App\Models\ExceptionRecord;
use App\Models\Risk;
use App\Models\User;
use App\Models\Vendor;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExceptionRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_admin_can_open_the_exception_register(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $exception = $this->exception();

        $this->actingAs($admin)
            ->get(ExceptionResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Legacy payroll exception')
            ->assertSee($exception->subject->name);
    }

    #[Test]
    public function a_viewer_can_read_the_justification_and_compensating_controls(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $exception = $this->exception();

        $this->actingAs($viewer)
            ->get(ExceptionResource::getUrl('view', ['record' => $exception]))
            ->assertOk()
            ->assertSee('The vendor cannot support SSO yet.')
            ->assertSee('Network allowlist and a monthly review.');
    }

    #[Test]
    public function the_register_is_read_only(): void
    {
        $exception = $this->exception();

        $this->assertFalse(ExceptionResource::canCreate());
        $this->assertFalse(ExceptionResource::canEdit($exception));
        $this->assertFalse(ExceptionResource::canDelete($exception));
        $this->assertFalse(ExceptionResource::canDeleteAny());
    }

    #[Test]
    public function the_register_shows_exceptions_for_every_subject_type(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $subjects = [
            [Control::factory()->create(['code' => 'AC-2', 'title' => 'Account management']), 'Temporary shared admin account'],
            [Vendor::factory()->create(['name' => 'Northwind Hosting']), 'Unencrypted backup exception'],
            [Asset::factory()->create(['asset_tag' => 'AST-001', 'name' => 'Payroll server']), 'Legacy agent exception'],
            [Risk::factory()->create(['name' => 'Supplier concentration']), 'Single-vendor exception'],
        ];

        foreach ($subjects as [$subject, $name]) {
            ExceptionRecord::factory()->approved()->create([
                'subject_type' => $subject::class,
                'subject_id' => $subject->id,
                'policy_id' => null,
                'name' => $name,
                'expiration_date' => today()->addMonth(),
            ]);
        }

        $response = $this->actingAs($admin)
            ->get(ExceptionResource::getUrl('index'))
            ->assertOk();

        foreach ($subjects as [$subject, $name]) {
            $response->assertSee($name)->assertSee($subject->name);
        }

        $response->assertSee('Control')->assertSee('Vendor')->assertSee('Asset')->assertSee('Risk');
    }

    private function exception(): ExceptionRecord
    {
        return ExceptionRecord::factory()->approved()->create([
            'name' => 'Legacy payroll exception',
            'justification' => 'The vendor cannot support SSO yet.',
            'risk_assessment' => 'A shared credential increases the blast radius.',
            'compensating_controls' => 'Network allowlist and a monthly review.',
            'expiration_date' => today()->addMonth(),
        ]);
    }
}
