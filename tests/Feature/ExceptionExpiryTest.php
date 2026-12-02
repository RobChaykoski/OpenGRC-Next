<?php

namespace Tests\Feature;

use App\Enums\ExceptionStatus;
use App\Models\Control;
use App\Models\ExceptionRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExceptionExpiryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_expires_only_approved_exceptions_past_their_date(): void
    {
        $expired = ExceptionRecord::factory()->approved()->create([
            'expiration_date' => today()->subDay(),
        ]);
        $future = ExceptionRecord::factory()->approved()->create([
            'expiration_date' => today()->addDay(),
        ]);
        $pending = ExceptionRecord::factory()->pending()->create([
            'expiration_date' => today()->subDay(),
        ]);
        $revoked = ExceptionRecord::factory()->revoked()->create([
            'expiration_date' => today()->subDay(),
        ]);

        $this->artisan('opengrc:exceptions:expire')->assertSuccessful();

        $this->assertSame(ExceptionStatus::Expired, $expired->fresh()?->status);
        $this->assertSame(ExceptionStatus::Approved, $future->fresh()?->status);
        $this->assertSame(ExceptionStatus::Pending, $pending->fresh()?->status);
        $this->assertSame(ExceptionStatus::Revoked, $revoked->fresh()?->status);
    }

    #[Test]
    public function a_dry_run_does_not_change_a_status(): void
    {
        $exception = ExceptionRecord::factory()->approved()->create([
            'expiration_date' => today()->subDay(),
        ]);

        $this->artisan('opengrc:exceptions:expire', ['--dry-run' => true])
            ->expectsOutputToContain('would be marked expired')
            ->assertSuccessful();

        $this->assertSame(ExceptionStatus::Approved, $exception->fresh()?->status);
    }

    #[Test]
    public function it_reports_when_there_is_nothing_to_expire(): void
    {
        ExceptionRecord::factory()->approved()->create([
            'expiration_date' => today()->addWeek(),
        ]);

        $this->artisan('opengrc:exceptions:expire')
            ->expectsOutputToContain('No exceptions to expire.')
            ->assertSuccessful();
    }

    #[Test]
    public function it_expires_control_exceptions_too(): void
    {
        $control = Control::factory()->create();

        $exception = ExceptionRecord::factory()->approved()->create([
            'subject_type' => Control::class,
            'subject_id' => $control->id,
            'policy_id' => null,
            'expiration_date' => today()->subDay(),
        ]);

        $this->artisan('opengrc:exceptions:expire')->assertSuccessful();

        $this->assertSame(ExceptionStatus::Expired, $exception->fresh()?->status);
    }
}
