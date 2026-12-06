<?php

namespace Tests\Feature\Stig;

use App\Enums\EvidenceSeverity;
use App\Models\Control;
use App\Models\ControlValidationRule;
use App\Models\Standard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StigRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['stig.cci_file' => null, 'stig.cci_controls' => [
            'CCI-001082' => ['SC-2'],
            'CCI-000052' => ['AC-9'],
            'CCI-001310' => ['SI-10'],
        ]]);
    }

    #[Test]
    public function it_imports_one_benchmark_scoped_rule_per_mapped_control(): void
    {
        $this->controls(['AC-9', 'SC-2', 'SI-10']);

        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();

        $rules = ControlValidationRule::query()->where('enabled', true)->get();

        $this->assertCount(3, $rules);

        $si = $rules->first(
            fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'check') === 'STIG-SI-10'
        );

        $this->assertNotNull($si);
        $this->assertSame('stig-ws2022', data_get($si->definition, 'pack'));
        $this->assertSame(
            ['windows-server-2022-security-technical-implementation-guide'],
            data_get($si->definition, 'match.benchmark_slug')
        );
        $this->assertSame('stig-checklist', data_get($si->definition, 'match.evidence_type'));
        $this->assertSame('controls.SI-10.failed', data_get($si->definition, 'assert.0.path'));
        $this->assertSame(0, data_get($si->definition, 'assert.0.value'));
        $this->assertSame('controls.SI-10.unknown', data_get($si->definition, 'assert.1.path'));
        $this->assertSame(EvidenceSeverity::Medium, $si->severity);
        $this->assertNull($si->source_id);
    }

    #[Test]
    public function re_running_the_import_is_idempotent(): void
    {
        $this->controls(['AC-9', 'SC-2', 'SI-10']);

        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();
        $this->artisan('opengrc:stig:rules:import')
            ->expectsOutputToContain('STIG rules imported')
            ->assertSuccessful();

        $this->assertSame(3, ControlValidationRule::query()->count());
        $this->assertSame(3, ControlValidationRule::query()->where('enabled', true)->count());
    }

    #[Test]
    public function a_changed_benchmark_slug_versions_the_rules(): void
    {
        $this->controls(['AC-9', 'SC-2', 'SI-10']);
        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();

        config()->set(
            'stig.benchmarks.ws2022.slug',
            'windows-server-2022-security-technical-implementation-guide-v2'
        );

        $this->artisan('opengrc:stig:rules:import')
            ->expectsOutputToContain('Versioned')
            ->assertSuccessful();

        $this->assertSame(6, ControlValidationRule::query()->count());
        $this->assertSame(3, ControlValidationRule::query()->where('enabled', true)->count());
        $this->assertSame(3, ControlValidationRule::query()->where('enabled', false)->count());
    }

    #[Test]
    public function a_control_that_is_not_imported_is_skipped_and_reported(): void
    {
        $this->controls(['SI-10']);

        $this->artisan('opengrc:stig:rules:import')
            ->expectsOutputToContain('No imported control for: AC-9, SC-2')
            ->assertSuccessful();

        $this->assertSame(1, ControlValidationRule::query()->where('enabled', true)->count());
    }

    #[Test]
    public function a_missing_standard_fails_before_writing(): void
    {
        $this->artisan('opengrc:stig:rules:import')->assertFailed();

        $this->assertSame(0, ControlValidationRule::query()->count());
    }

    #[Test]
    public function a_dry_run_writes_nothing(): void
    {
        $this->controls(['AC-9', 'SC-2', 'SI-10']);

        $this->artisan('opengrc:stig:rules:import', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame(0, ControlValidationRule::query()->count());
    }

    /**
     * @param  list<string>  $codes
     */
    private function controls(array $codes): Standard
    {
        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);

        foreach ($codes as $code) {
            Control::factory()->create(['code' => $code, 'standard_id' => $standard->getKey()]);
        }

        return $standard;
    }
}
