<?php

namespace Tests\Feature\Network;

use App\Enums\EvidenceSeverity;
use App\Models\Control;
use App\Models\ControlValidationRule;
use App\Models\Standard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NetworkPostureRulesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_imports_the_pack_as_enabled_rules_with_the_pack_metadata(): void
    {
        $this->controls();

        $this->artisan('opengrc:network:rules:import')->assertSuccessful();

        $rules = ControlValidationRule::query()->where('enabled', true)->get();

        $this->assertCount(14, $rules);
        $this->assertSame(14, ControlValidationRule::query()->count());

        $telnet = $rules->first(
            fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'check') === 'NET-MGMT-001'
        );

        $this->assertNotNull($telnet);
        $this->assertSame('stig-opnsense', data_get($telnet->definition, 'pack'));
        $this->assertSame('CTRL-NET-002', data_get($telnet->definition, 'outcome'));
        $this->assertSame('network-posture', data_get($telnet->definition, 'match.evidence_type'));
        $this->assertSame('facts.management.telnetEnabled', data_get($telnet->definition, 'assert.0.path'));
        $this->assertSame(EvidenceSeverity::High, $telnet->severity);
        $this->assertNull($telnet->source_id);
    }

    #[Test]
    public function re_running_the_import_is_idempotent(): void
    {
        $this->controls();

        $this->artisan('opengrc:network:rules:import')->assertSuccessful();
        $this->artisan('opengrc:network:rules:import')
            ->expectsOutputToContain('Network posture rules imported')
            ->assertSuccessful();

        $this->assertSame(14, ControlValidationRule::query()->count());
        $this->assertSame(14, ControlValidationRule::query()->where('enabled', true)->count());
    }

    #[Test]
    public function a_pack_version_bump_does_not_disable_every_rule(): void
    {
        $this->controls();
        $this->artisan('opengrc:network:rules:import')->assertSuccessful();

        config()->set('network_posture.packs.stig-opnsense.version', 2);

        $this->artisan('opengrc:network:rules:import')->assertSuccessful();

        $this->assertSame(14, ControlValidationRule::query()->count());
        $this->assertSame(14, ControlValidationRule::query()->where('enabled', true)->count());
        $this->assertSame(
            2,
            ControlValidationRule::query()->where('enabled', true)->first()->definition['pack_version']
        );
    }

    #[Test]
    public function a_changed_check_creates_a_new_version_and_disables_the_old_rule(): void
    {
        $this->controls();
        $this->artisan('opengrc:network:rules:import')->assertSuccessful();

        config()->set('network_posture.packs.stig-opnsense.checks.0.assert.0.value', true);

        $this->artisan('opengrc:network:rules:import')
            ->expectsOutputToContain('Versioned')
            ->assertSuccessful();

        $this->assertSame(15, ControlValidationRule::query()->count());
        $this->assertSame(14, ControlValidationRule::query()->where('enabled', true)->count());

        $versions = ControlValidationRule::query()
            ->whereHas('control', fn ($query) => $query->where('code', 'CM-6'))
            ->orderBy('version')
            ->get();

        $this->assertCount(2, $versions);
        $this->assertFalse($versions[0]->enabled);
        $this->assertSame(1, $versions[0]->version);
        $this->assertTrue($versions[1]->enabled);
        $this->assertSame(2, $versions[1]->version);
        $this->assertTrue(data_get($versions[1]->definition, 'assert.0.value'));
    }

    #[Test]
    public function a_check_whose_control_is_not_imported_is_skipped_and_reported(): void
    {
        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);
        Control::factory()->create(['code' => 'CM-6', 'standard_id' => $standard->getKey()]);

        $this->artisan('opengrc:network:rules:import')
            ->expectsOutputToContain('No imported control for: SC-8')
            ->assertSuccessful();

        $this->assertSame(1, ControlValidationRule::query()->where('enabled', true)->count());
    }

    #[Test]
    public function a_missing_standard_fails_before_writing(): void
    {
        $this->artisan('opengrc:network:rules:import')->assertFailed();

        $this->assertSame(0, ControlValidationRule::query()->count());
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $this->controls();

        $this->artisan('opengrc:network:rules:import', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame(0, ControlValidationRule::query()->count());
    }

    private function controls(): Standard
    {
        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);

        foreach (['CM-6', 'CM-3', 'SC-8', 'AC-17', 'IA-5', 'IA-2', 'AU-2', 'AU-8', 'SC-7', 'SI-2'] as $code) {
            Control::factory()->create(['code' => $code, 'standard_id' => $standard->getKey()]);
        }

        return $standard;
    }
}
