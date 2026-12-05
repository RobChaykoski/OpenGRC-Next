<?php

namespace Tests\Feature\Network;

use App\Enums\UserRole;
use App\Filament\Pages\NetworkPosture;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\CanonicalControl;
use App\Models\Control;
use App\Models\Standard;
use App\Models\User;
use App\Services\Evidence\ControlValidator;
use App\Services\Network\NetworkPostureIngestor;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NetworkPosturePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_empty_page_explains_how_to_produce_a_capture_without_showing_commands_to_a_viewer(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($viewer)
            ->get(NetworkPosture::getUrl())
            ->assertOk()
            ->assertSee(__('network_posture.empty.heading'))
            ->assertDontSee('python3 tools/network-posture-client');
    }

    #[Test]
    public function an_admin_sees_the_devices_and_the_failing_checks(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);

        $outcome = CanonicalControl::query()->create([
            'code' => 'CTRL-NET-002',
            'name' => 'Network device hardening',
            'priority' => 1,
            'frequency' => 'weekly',
        ]);

        foreach (['CM-6', 'CM-3', 'SC-8', 'AC-17', 'IA-5', 'IA-2', 'AU-2', 'AU-8', 'SC-7', 'SI-2'] as $code) {
            Control::factory()
                ->create(['code' => $code, 'standard_id' => $standard->getKey()])
                ->canonicalOutcomes()
                ->attach($outcome->getKey(), ['source' => 'config']);
        }

        $this->artisan('opengrc:network:rules:import')->assertSuccessful();

        $document = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/network-posture/opnsense.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $document['capturedAt'] = now()->toIso8601ZuluString();

        foreach ($document['devices'] as $index => $device) {
            $document['devices'][$index]['lastSeenAt'] = now()->subMinute()->toIso8601ZuluString();
        }

        app(NetworkPostureIngestor::class)->ingest($document);
        app(ControlValidator::class)->validateAll();

        $this->actingAs($admin)
            ->get(NetworkPosture::getUrl())
            ->assertOk()
            ->assertSee(__('network_posture.title'))
            ->assertSee('edge-fw-01')
            ->assertSee('edge-fw-02')
            ->assertSee(__('network_posture.badges.no_baseline'))
            ->assertSee(__('network_posture.failures.heading'))
            ->assertSee('Telnet management is disabled')
            ->assertDontSee('network_posture.failures.heading');
    }
}
