<?php

namespace Tests\Feature;

use App\Filament\Resources\ExceptionResource;
use App\Models\ExceptionRecord;
use App\Models\User;
use App\Services\ExceptionExpiryReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExceptionReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    #[Test]
    public function an_exception_entering_the_window_notifies_its_requester_and_approver(): void
    {
        [$requester, $approver, $exception] = $this->exception(today()->addDays(3), 'Legacy TLS 1.1');

        $this->artisan('opengrc:exceptions:notify')->assertSuccessful();

        foreach ([$requester, $approver] as $recipient) {
            $notification = $recipient->notifications()->sole();

            $this->assertSame('Exception expiring soon', $notification->data['title']);
            $this->assertSame('warning', $notification->data['status']);
            $this->assertStringContainsString(
                'Legacy TLS 1.1 for '.$exception->subjectLabel().' (Policy) expires on '.today()->addDays(3)->toDateString().', in 3 days',
                $notification->data['body'],
            );
            $this->assertStringContainsString(
                ExceptionResource::getUrl('view', ['record' => $exception], panel: 'app'),
                (string) json_encode($notification->data, JSON_UNESCAPED_SLASHES),
            );
        }
    }

    #[Test]
    public function an_exception_expiring_today_is_a_danger_notice(): void
    {
        [$requester] = $this->exception(today());

        $this->artisan('opengrc:exceptions:notify')->assertSuccessful();

        $notification = $requester->notifications()->sole();

        $this->assertSame('Exception expires today', $notification->data['title']);
        $this->assertSame('danger', $notification->data['status']);
        $this->assertStringContainsString(
            'expires today, '.today()->toDateString(),
            $notification->data['body'],
        );
    }

    #[Test]
    public function an_exception_outside_the_window_is_not_notified(): void
    {
        [$requester] = $this->exception(today()->addDays(30));

        $this->artisan('opengrc:exceptions:notify')->assertSuccessful();

        $this->assertSame(0, $requester->notifications()->count());
    }

    #[Test]
    public function a_pending_request_is_not_notified_before_it_is_approved(): void
    {
        [$requester, $approver] = $this->users();

        ExceptionRecord::factory()->pending()->create([
            'requested_by' => $requester->id,
            'expiration_date' => today()->addDays(3),
        ]);

        $this->artisan('opengrc:exceptions:notify')->assertSuccessful();

        $this->assertSame(0, $requester->notifications()->count());
        $this->assertSame(0, $approver->notifications()->count());
    }

    #[Test]
    public function an_already_expired_or_revoked_exception_is_not_notified(): void
    {
        [$requester] = $this->users();

        ExceptionRecord::factory()->expired()->create([
            'requested_by' => $requester->id,
            'expiration_date' => today()->subDay(),
        ]);
        ExceptionRecord::factory()->revoked()->create([
            'requested_by' => $requester->id,
            'expiration_date' => today()->addDays(3),
        ]);

        $this->artisan('opengrc:exceptions:notify')->assertSuccessful();

        $this->assertSame(0, $requester->notifications()->count());
    }

    #[Test]
    public function an_approved_exception_without_an_expiration_date_is_not_notified(): void
    {
        [$requester] = $this->users();

        ExceptionRecord::factory()->approved()->create([
            'requested_by' => $requester->id,
            'expiration_date' => null,
        ]);

        $this->artisan('opengrc:exceptions:notify')->assertSuccessful();

        $this->assertSame(0, $requester->notifications()->count());
    }

    #[Test]
    public function a_soft_deleted_exception_is_not_notified(): void
    {
        [$requester, , $exception] = $this->exception(today()->addDays(3));

        $exception->delete();

        $this->artisan('opengrc:exceptions:notify')->assertSuccessful();

        $this->assertSame(0, $requester->notifications()->count());
    }

    #[Test]
    public function an_exception_without_a_requester_or_approver_is_counted_as_unrouted(): void
    {
        ExceptionRecord::factory()->approved()->create([
            'requested_by' => null,
            'approved_by' => null,
            'expiration_date' => today()->addDays(3),
        ]);

        $report = app(ExceptionExpiryReminder::class)->send(14);

        $this->assertSame(1, $report['expiring']);
        $this->assertSame(1, $report['unrouted']);
        $this->assertSame(0, $report['notified']);
    }

    #[Test]
    public function a_daily_run_does_not_repeat_the_same_reminder(): void
    {
        [$requester, $approver] = $this->exception(today()->addDays(2));

        $first = app(ExceptionExpiryReminder::class)->send(14);
        $second = app(ExceptionExpiryReminder::class)->send(14);

        $this->assertSame(1, $first['notified']);
        $this->assertSame(2, $first['deliveries']);
        $this->assertSame(0, $second['notified']);
        $this->assertSame(1, $second['skipped']);
        $this->assertSame(1, $requester->notifications()->count());
        $this->assertSame(1, $approver->notifications()->count());
    }

    #[Test]
    public function a_new_expiration_date_can_notify_again(): void
    {
        [$requester, , $exception] = $this->exception(today()->addDays(2));

        app(ExceptionExpiryReminder::class)->send(14);

        $exception->forceFill(['expiration_date' => today()->addDays(9)])->save();

        $report = app(ExceptionExpiryReminder::class)->send(14);

        $this->assertSame(1, $report['notified']);
        $this->assertSame(2, $requester->notifications()->count());
    }

    #[Test]
    public function a_dry_run_writes_nothing_and_does_not_consume_the_reminder(): void
    {
        [$requester] = $this->exception(today()->addDays(2));

        $dryRun = app(ExceptionExpiryReminder::class)->send(14, true);

        $this->assertSame(1, $dryRun['expiring']);
        $this->assertSame(0, $dryRun['notified']);
        $this->assertSame(1, $dryRun['would_notify']);
        $this->assertSame(0, $requester->notifications()->count());

        $real = app(ExceptionExpiryReminder::class)->send(14);

        $this->assertSame(1, $real['notified']);
        $this->assertSame(1, $requester->notifications()->count());
    }

    #[Test]
    public function the_window_can_be_narrowed_for_a_one_off_run(): void
    {
        [$near] = $this->exception(today()->addDay());
        [$far] = $this->exception(today()->addDays(5));

        $report = app(ExceptionExpiryReminder::class)->send(1);

        $this->assertSame(1, $report['expiring']);
        $this->assertSame(1, $near->notifications()->count());
        $this->assertSame(0, $far->notifications()->count());
    }

    #[Test]
    public function the_json_report_is_machine_readable(): void
    {
        $this->exception(today()->addDays(2));

        Artisan::call('opengrc:exceptions:notify', ['--json' => true]);

        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(14, $report['window_days']);
        $this->assertSame(1, $report['expiring']);
        $this->assertSame(1, $report['notified']);
        $this->assertFalse($report['dry_run']);
    }

    /**
     * @return array{0: User, 1: User, 2: ExceptionRecord}
     */
    private function exception(\DateTimeInterface $expires, string $name = 'Temporary waiver'): array
    {
        [$requester, $approver] = $this->users();

        $exception = ExceptionRecord::factory()->approved()->create([
            'name' => $name,
            'requested_by' => $requester->id,
            'approved_by' => $approver->id,
            'expiration_date' => $expires,
        ]);

        return [$requester, $approver, $exception];
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function users(): array
    {
        return [
            User::factory()->create(['name' => 'Rita Requester']),
            User::factory()->create(['name' => 'Alan Approver']),
        ];
    }
}
