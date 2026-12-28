<?php

namespace Tests\Feature\Evidence;

use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\EvidenceSourceResource;
use App\Filament\Admin\Resources\EvidenceSourceResource\Pages\ListEvidenceSources;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use App\Policies\EvidenceSourcePolicy;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvidenceSourceUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_admin_can_open_the_source_editor(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)
            ->get(EvidenceSourceResource::getUrl('index'))
            ->assertOk();

        $this->actingAs($admin)
            ->get(EvidenceSourceResource::getUrl('create'))
            ->assertOk();
    }

    #[Test]
    public function an_editor_cannot_open_the_source_editor(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->get(EvidenceSourceResource::getUrl('index'))
            ->assertForbidden();
    }

    #[Test]
    public function the_edit_form_does_not_leak_the_stored_password(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $source = $this->source();

        $this->actingAs($admin)
            ->get(EvidenceSourceResource::getUrl('edit', ['record' => $source]))
            ->assertOk()
            ->assertDontSee('super-secret-password')
            ->assertSee(__('evidence.source.form.password_help'));
    }

    #[Test]
    public function merging_a_blank_password_preserves_the_stored_one(): void
    {
        $existing = ['password' => 'old-secret', 'base_url' => 'https://old.test'];
        $submitted = ['base_url' => 'https://new.test'];

        $merged = EvidenceSource::mergeConfiguration($existing, $submitted);

        $this->assertSame('old-secret', $merged['password']);
        $this->assertSame('https://new.test', $merged['base_url']);
    }

    #[Test]
    public function a_new_password_replaces_the_stored_one(): void
    {
        $merged = EvidenceSource::mergeConfiguration(
            ['password' => 'old-secret'],
            ['password' => 'new-secret']
        );

        $this->assertSame('new-secret', $merged['password']);
    }

    #[Test]
    public function merging_a_blank_patch_policy_password_preserves_the_stored_one(): void
    {
        $merged = EvidenceSource::mergeConfiguration(
            ['patching_password' => 'old-policy-secret'],
            ['patching_username' => 'opengrc-reader']
        );

        $this->assertSame('old-policy-secret', $merged['patching_password']);
        $this->assertSame('opengrc-reader', $merged['patching_username']);
    }

    #[Test]
    public function the_patchmon_form_shows_policy_reader_fields_without_the_stored_password(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $source = EvidenceSource::create([
            'name' => 'PatchMon policies test',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://patchmon.test/api/v1/api',
                'username' => 'opengrc',
                'password' => 'super-secret-password',
                'collect_patch_policies' => true,
                'patching_username' => 'opengrc-reader',
                'patching_password' => 'super-secret-policy-password',
            ],
        ]);

        $this->actingAs($admin)
            ->get(EvidenceSourceResource::getUrl('edit', ['record' => $source]))
            ->assertOk()
            ->assertDontSee('super-secret-policy-password')
            ->assertSee(__('evidence.source.form.collect_patch_policies'))
            ->assertSee(__('evidence.source.form.patching_username'))
            ->assertSee(__('evidence.source.form.patching_password_help'));
    }

    #[Test]
    public function the_edit_form_does_not_leak_the_stored_token(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $source = $this->openMetadataSource();

        $this->actingAs($admin)
            ->get(EvidenceSourceResource::getUrl('edit', ['record' => $source]))
            ->assertOk()
            ->assertDontSee('super-secret-token')
            ->assertSee(__('evidence.source.form.token_help'));
    }

    #[Test]
    public function merging_a_blank_token_preserves_the_stored_one(): void
    {
        $existing = ['token' => 'old-token', 'base_url' => 'https://old.test'];
        $submitted = ['base_url' => 'https://new.test'];

        $merged = EvidenceSource::mergeConfiguration($existing, $submitted);

        $this->assertSame('old-token', $merged['token']);
        $this->assertSame('https://new.test', $merged['base_url']);
    }

    #[Test]
    public function the_gophish_form_shows_the_campaign_bounds_and_never_the_stored_key(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $source = $this->gophishSource();

        $this->actingAs($admin)
            ->get(EvidenceSourceResource::getUrl('edit', ['record' => $source]))
            ->assertOk()
            ->assertDontSee('gophish-api-key')
            ->assertSee(__('evidence.source.form.token_help_gophish'))
            ->assertSee(__('evidence.source.form.lookback_days'))
            ->assertSee(__('evidence.source.form.max_campaigns'));
    }

    #[Test]
    public function the_wazuh_form_shows_the_optional_monitoring_capabilities(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $source = EvidenceSource::create([
            'name' => 'Wazuh test',
            'type' => EvidenceSourceType::Wazuh,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://wazuh.test:55000',
                'username' => 'opengrc',
                'password' => 'super-secret-password',
            ],
        ]);

        $this->actingAs($admin)
            ->get(EvidenceSourceResource::getUrl('edit', ['record' => $source]))
            ->assertOk()
            ->assertDontSee('super-secret-password')
            ->assertSee(__('evidence.source.form.collect_fim'))
            ->assertSee(__('evidence.source.form.collect_rootcheck'));
    }

    #[Test]
    public function a_new_token_replaces_the_stored_one(): void
    {
        $merged = EvidenceSource::mergeConfiguration(
            ['token' => 'old-token'],
            ['token' => 'new-token']
        );

        $this->assertSame('new-token', $merged['token']);
    }

    #[Test]
    public function an_admin_can_test_a_connection_without_writing_evidence(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $source = $this->source();

        Http::fake([
            'https://patchmon.test/api/hosts' => Http::response([
                'hosts' => [[
                    'id' => 'h1',
                    'hostname' => 'web-01',
                    'friendly_name' => 'Web 01',
                    'ip' => '10.0.0.10',
                    'host_groups' => [['id' => 'g1', 'name' => 'Prod']],
                ]],
                'total' => 1,
            ]),
            'https://patchmon.test/api/hosts/h1/stats' => Http::response([
                'security_updates' => 0,
                'outdated_packages' => 0,
                'total_installed_packages' => 10,
            ]),
            'https://patchmon.test/api/hosts/h1/system' => Http::response([
                'needs_reboot' => false,
                'kernel_version' => '7.3.3',
            ]),
            'https://patchmon.test/api/hosts/h1/package_reports' => Http::response([
                'reports' => [[
                    'date' => '2026-12-25T09:00:00Z',
                    'status' => 'success',
                    'security_updates' => 0,
                    'outdated_packages' => 0,
                ]],
            ]),
            'https://patchmon.test/api/hosts/h1/agent_queue' => Http::response([
                'queue_status' => ['active' => 0, 'waiting' => 0, 'failed' => 0, 'delayed' => 0],
            ]),
        ]);

        $this->actingAs($admin);

        Livewire::test(ListEvidenceSources::class)
            ->callTableAction('testConnection', $source)
            ->assertHasNoTableActionErrors()
            ->assertNotified(__('evidence.source.notifications.test_ok'));

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceJob::query()->count());
    }

    #[Test]
    public function only_admins_pass_the_source_policy(): void
    {
        $source = $this->source();
        $policy = new EvidenceSourcePolicy;

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->assertTrue($policy->viewAny($admin));
        $this->assertTrue($policy->update($admin, $source));

        foreach ([$editor, $viewer] as $user) {
            $this->assertFalse($policy->viewAny($user));
            $this->assertFalse($policy->view($user, $source));
            $this->assertFalse($policy->update($user, $source));
        }
    }

    protected function source(): EvidenceSource
    {
        return EvidenceSource::create([
            'name' => 'PatchMon',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://patchmon.test/api',
                'username' => 'opengrc',
                'password' => 'super-secret-password',
            ],
        ]);
    }

    protected function openMetadataSource(): EvidenceSource
    {
        return EvidenceSource::create([
            'name' => 'OpenMetadata',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://openmetadata.test/api',
                'token' => 'super-secret-token',
            ],
        ]);
    }

    protected function gophishSource(): EvidenceSource
    {
        return EvidenceSource::create([
            'name' => 'Gophish',
            'type' => EvidenceSourceType::Gophish,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://gophish.test',
                'token' => 'gophish-api-key',
                'lookback_days' => 90,
                'max_campaigns' => 10,
            ],
        ]);
    }
}
