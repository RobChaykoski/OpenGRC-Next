<?php

namespace Tests\Feature;

use App\Enums\ExceptionStatus;
use App\Models\Control;
use App\Models\ExceptionRecord;
use App\Models\Policy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExceptionRecordTest extends TestCase
{
    use RefreshDatabase, WithFaker;

    #[Test]
    public function exception_can_be_created_with_required_fields(): void
    {
        $policy = Policy::factory()->create();

        $exception = ExceptionRecord::create([
            'policy_id' => $policy->id,
            'name' => 'Test Exception',
            'status' => ExceptionStatus::Pending,
        ]);

        $this->assertDatabaseHas('exceptions', [
            'policy_id' => $policy->id,
            'name' => 'Test Exception',
            'status' => 'pending',
        ]);

        $this->assertEquals('Test Exception', $exception->name);
        $this->assertEquals(ExceptionStatus::Pending, $exception->status);
    }

    #[Test]
    public function exception_can_be_created_with_all_fields(): void
    {
        $policy = Policy::factory()->create();
        $requester = User::factory()->create();
        $approver = User::factory()->create();

        $exception = ExceptionRecord::create([
            'policy_id' => $policy->id,
            'name' => 'Full Exception',
            'description' => 'This is a detailed exception description.',
            'justification' => 'Business critical requirement.',
            'risk_assessment' => 'Low risk due to compensating controls.',
            'compensating_controls' => 'Additional monitoring in place.',
            'status' => ExceptionStatus::Approved,
            'requested_date' => '2024-01-15',
            'effective_date' => '2024-02-01',
            'expiration_date' => '2024-12-31',
            'requested_by' => $requester->id,
            'approved_by' => $approver->id,
        ]);

        $this->assertDatabaseHas('exceptions', [
            'policy_id' => $policy->id,
            'name' => 'Full Exception',
            'status' => 'approved',
        ]);

        $this->assertEquals('This is a detailed exception description.', $exception->description);
        $this->assertEquals('Business critical requirement.', $exception->justification);
        $this->assertEquals($requester->id, $exception->requested_by);
        $this->assertEquals($approver->id, $exception->approved_by);
    }

    #[Test]
    public function exception_belongs_to_policy(): void
    {
        $policy = Policy::factory()->create(['name' => 'Test Policy']);
        $exception = ExceptionRecord::factory()->create([
            'policy_id' => $policy->id,
        ]);

        $this->assertInstanceOf(Policy::class, $exception->subject);
        $this->assertEquals('Test Policy', $exception->subject->name);
        $this->assertEquals($policy->id, $exception->subject->id);
    }

    #[Test]
    public function exception_belongs_to_requester(): void
    {
        $requester = User::factory()->create(['name' => 'Requester User']);
        $exception = ExceptionRecord::factory()->create([
            'requested_by' => $requester->id,
        ]);

        $this->assertInstanceOf(User::class, $exception->requester);
        $this->assertEquals('Requester User', $exception->requester->name);
        $this->assertEquals($requester->id, $exception->requester->id);
    }

    #[Test]
    public function exception_belongs_to_approver(): void
    {
        $approver = User::factory()->create(['name' => 'Approver User']);
        $exception = ExceptionRecord::factory()->approved()->create([
            'approved_by' => $approver->id,
        ]);

        $this->assertInstanceOf(User::class, $exception->approver);
        $this->assertEquals('Approver User', $exception->approver->name);
        $this->assertEquals($approver->id, $exception->approver->id);
    }

    #[Test]
    public function exception_belongs_to_creator(): void
    {
        $user = User::factory()->create(['name' => 'Creator User']);
        $policy = Policy::factory()->create();
        $this->actingAs($user);

        $exception = ExceptionRecord::create([
            'policy_id' => $policy->id,
            'name' => 'Test Exception',
            'status' => ExceptionStatus::Pending,
        ]);

        $this->assertInstanceOf(User::class, $exception->creator);
        $this->assertEquals('Creator User', $exception->creator->name);
        $this->assertEquals($user->id, $exception->created_by);
    }

    #[Test]
    public function exception_belongs_to_updater(): void
    {
        $creator = User::factory()->create(['name' => 'Creator']);
        $updater = User::factory()->create(['name' => 'Updater']);
        $policy = Policy::factory()->create();

        $this->actingAs($creator);
        $exception = ExceptionRecord::create([
            'policy_id' => $policy->id,
            'name' => 'Test Exception',
            'status' => ExceptionStatus::Pending,
        ]);

        $this->actingAs($updater);
        $exception->update(['name' => 'Updated Exception Name']);

        $exception->refresh();
        $this->assertInstanceOf(User::class, $exception->updater);
        $this->assertEquals('Updater', $exception->updater->name);
        $this->assertEquals($updater->id, $exception->updated_by);
    }

    #[Test]
    public function exception_status_enum_casting(): void
    {
        $exception = ExceptionRecord::factory()->pending()->create();

        $this->assertInstanceOf(ExceptionStatus::class, $exception->status);
        $this->assertEquals(ExceptionStatus::Pending, $exception->status);
        $this->assertEquals('pending', $exception->status->value);
    }

    #[Test]
    public function exception_requested_date_casting(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'requested_date' => '2024-03-15',
        ]);

        $this->assertInstanceOf(Carbon::class, $exception->requested_date);
        $this->assertEquals('2024-03-15', $exception->requested_date->format('Y-m-d'));
    }

    #[Test]
    public function exception_effective_date_casting(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'effective_date' => '2024-04-01',
        ]);

        $this->assertInstanceOf(Carbon::class, $exception->effective_date);
        $this->assertEquals('2024-04-01', $exception->effective_date->format('Y-m-d'));
    }

    #[Test]
    public function exception_expiration_date_casting(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'expiration_date' => '2024-12-31',
        ]);

        $this->assertInstanceOf(Carbon::class, $exception->expiration_date);
        $this->assertEquals('2024-12-31', $exception->expiration_date->format('Y-m-d'));
    }

    #[Test]
    public function exception_is_active_when_approved_and_within_dates(): void
    {
        $exception = ExceptionRecord::factory()->approved()->create([
            'effective_date' => now()->subDays(10),
            'expiration_date' => now()->addDays(30),
        ]);

        $this->assertTrue($exception->isActive());
    }

    #[Test]
    public function exception_is_not_active_when_pending(): void
    {
        $exception = ExceptionRecord::factory()->pending()->create([
            'effective_date' => now()->subDays(10),
            'expiration_date' => now()->addDays(30),
        ]);

        $this->assertFalse($exception->isActive());
    }

    #[Test]
    public function exception_is_not_active_when_denied(): void
    {
        $exception = ExceptionRecord::factory()->denied()->create([
            'effective_date' => now()->subDays(10),
            'expiration_date' => now()->addDays(30),
        ]);

        $this->assertFalse($exception->isActive());
    }

    #[Test]
    public function exception_is_not_active_before_effective_date(): void
    {
        $exception = ExceptionRecord::factory()->approved()->create([
            'effective_date' => now()->addDays(5),
            'expiration_date' => now()->addDays(30),
        ]);

        $this->assertFalse($exception->isActive());
    }

    #[Test]
    public function exception_is_not_active_after_expiration_date(): void
    {
        $exception = ExceptionRecord::factory()->approved()->create([
            'effective_date' => now()->subDays(30),
            'expiration_date' => now()->subDays(1),
        ]);

        $this->assertFalse($exception->isActive());
    }

    #[Test]
    public function exception_is_active_with_no_expiration_date(): void
    {
        $exception = ExceptionRecord::factory()->approved()->create([
            'effective_date' => now()->subDays(10),
            'expiration_date' => null,
        ]);

        $this->assertTrue($exception->isActive());
    }

    #[Test]
    public function exception_is_expired_after_expiration_date(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'expiration_date' => now()->subDays(5),
        ]);

        $this->assertTrue($exception->isExpired());
    }

    #[Test]
    public function exception_is_not_expired_before_expiration_date(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'expiration_date' => now()->addDays(5),
        ]);

        $this->assertFalse($exception->isExpired());
    }

    #[Test]
    public function exception_is_not_expired_with_no_expiration_date(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'expiration_date' => null,
        ]);

        $this->assertFalse($exception->isExpired());
    }

    #[Test]
    public function exception_scope_active(): void
    {
        $activeException = ExceptionRecord::factory()->approved()->create([
            'effective_date' => now()->subDays(10),
            'expiration_date' => now()->addDays(30),
        ]);

        $pendingException = ExceptionRecord::factory()->pending()->create();

        $expiredException = ExceptionRecord::factory()->approved()->create([
            'expiration_date' => now()->subDays(5),
        ]);

        $activeExceptions = ExceptionRecord::active()->get();

        $this->assertTrue($activeExceptions->contains($activeException));
        $this->assertFalse($activeExceptions->contains($pendingException));
        $this->assertFalse($activeExceptions->contains($expiredException));
    }

    #[Test]
    public function exception_scope_pending(): void
    {
        $pendingException = ExceptionRecord::factory()->pending()->create();
        $approvedException = ExceptionRecord::factory()->approved()->create();

        $pendingExceptions = ExceptionRecord::pending()->get();

        $this->assertTrue($pendingExceptions->contains($pendingException));
        $this->assertFalse($pendingExceptions->contains($approvedException));
    }

    #[Test]
    public function exception_scope_expired(): void
    {
        $expiredException = ExceptionRecord::factory()->approved()->create([
            'expiration_date' => now()->subDays(5),
        ]);

        $activeException = ExceptionRecord::factory()->approved()->create([
            'expiration_date' => now()->addDays(30),
        ]);

        $pendingException = ExceptionRecord::factory()->pending()->create([
            'expiration_date' => now()->subDays(5),
        ]);

        $expiredExceptions = ExceptionRecord::expired()->get();

        $this->assertTrue($expiredExceptions->contains($expiredException));
        $this->assertFalse($expiredExceptions->contains($activeException));
        $this->assertFalse($expiredExceptions->contains($pendingException));
    }

    #[Test]
    public function exception_can_be_soft_deleted(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'name' => 'Delete Me Exception',
        ]);

        $exceptionId = $exception->id;
        $exception->delete();

        $this->assertSoftDeleted('exceptions', ['id' => $exceptionId]);
        $this->assertNull(ExceptionRecord::find($exceptionId));
        $this->assertNotNull(ExceptionRecord::withTrashed()->find($exceptionId));
    }

    #[Test]
    public function exception_can_be_restored_after_soft_delete(): void
    {
        $exception = ExceptionRecord::factory()->create([
            'name' => 'Restore Test Exception',
        ]);

        $exceptionId = $exception->id;
        $exception->delete();

        $this->assertSoftDeleted('exceptions', ['id' => $exceptionId]);

        $deletedException = ExceptionRecord::withTrashed()->find($exceptionId);
        $deletedException->restore();

        $this->assertDatabaseHas('exceptions', [
            'id' => $exceptionId,
            'name' => 'Restore Test Exception',
        ]);
        $this->assertNotNull(ExceptionRecord::find($exceptionId));
    }

    #[Test]
    public function exception_factory_creates_valid_exception(): void
    {
        $exception = ExceptionRecord::factory()->create();

        $this->assertDatabaseHas('exceptions', [
            'id' => $exception->id,
        ]);

        $this->assertNotNull($exception->name);
        $this->assertNotNull($exception->subject_id);
        $this->assertInstanceOf(ExceptionStatus::class, $exception->status);
    }

    #[Test]
    public function exception_factory_pending_state(): void
    {
        $exception = ExceptionRecord::factory()->pending()->create();

        $this->assertEquals(ExceptionStatus::Pending, $exception->status);
        $this->assertNull($exception->approved_by);
    }

    #[Test]
    public function exception_factory_approved_state(): void
    {
        $exception = ExceptionRecord::factory()->approved()->create();

        $this->assertEquals(ExceptionStatus::Approved, $exception->status);
        $this->assertNotNull($exception->approved_by);
    }

    #[Test]
    public function exception_factory_denied_state(): void
    {
        $exception = ExceptionRecord::factory()->denied()->create();

        $this->assertEquals(ExceptionStatus::Denied, $exception->status);
    }

    #[Test]
    public function exception_factory_expired_state(): void
    {
        $exception = ExceptionRecord::factory()->expired()->create();

        $this->assertEquals(ExceptionStatus::Expired, $exception->status);
        $this->assertTrue($exception->expiration_date->isPast());
    }

    #[Test]
    public function exception_factory_revoked_state(): void
    {
        $exception = ExceptionRecord::factory()->revoked()->create();

        $this->assertEquals(ExceptionStatus::Revoked, $exception->status);
    }

    #[Test]
    public function exception_can_be_scoped_to_a_control(): void
    {
        $control = Control::factory()->create(['code' => 'AC-2', 'title' => 'Account management']);

        $exception = ExceptionRecord::factory()->create([
            'subject_type' => Control::class,
            'subject_id' => $control->id,
            'policy_id' => null,
        ]);

        $this->assertInstanceOf(Control::class, $exception->subject);
        $this->assertSame('AC-2 Account management', $exception->subjectLabel());
        $this->assertSame('Control', $exception->subjectTypeLabel());
        $this->assertNull($exception->policy_id);
        $this->assertTrue($control->exceptions()->whereKey($exception->id)->exists());
    }

    #[Test]
    public function an_exception_must_be_scoped_to_a_subject(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ExceptionRecord::create([
            'name' => 'Unattached exception',
            'status' => ExceptionStatus::Pending,
        ]);
    }

    #[Test]
    public function an_unsupported_subject_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        ExceptionRecord::create([
            'subject_type' => User::class,
            'subject_id' => $user->id,
            'name' => 'Wrong subject',
            'status' => ExceptionStatus::Pending,
        ]);
    }
}
