<?php

namespace Tests\Feature\Stig;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSeverity;
use App\Enums\FindingStatus;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceRecord;
use App\Models\Finding;
use App\Models\Standard;
use App\Services\Evidence\ControlValidator;
use App\Services\Stig\StigIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The end-to-end claim: a failing STIG check becomes a failed control and a
 * finding, a passing benchmark does not affect another benchmark, and fixing
 * the check clears both.
 */
class StigValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        config(['stig.cci_file' => null, 'stig.cci_controls' => [
            'CCI-001082' => ['SC-2'],
            'CCI-000052' => ['AC-9'],
            'CCI-001310' => ['SI-10'],
        ]]);
    }

    #[Test]
    public function a_failing_check_fails_the_control_and_opens_a_finding(): void
    {
        $this->catalogue();
        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();

        $this->ingestor()->ingestFile($this->path());

        $run = app(ControlValidator::class)->validateAll();

        $this->assertSame(3, $run->validations);
        $this->assertSame(1, $run->failed);
        $this->assertSame(2, $run->effective);
        $this->assertSame(1, $run->findingsOpened);

        $finding = Finding::query()->sole();

        $this->assertSame('ws2022-01', $finding->asset?->hostname);

        $si = $this->rule('STIG-SI-10');
        $validation = ControlValidation::query()
            ->where('rule_id', $si->getKey())
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(ControlStatus::Failed, $validation->status);
        $this->assertSame($si->version, $validation->rule_version);
        $this->assertSame('controls.SI-10.failed', $validation->result['checks'][0]['path']);
        $this->assertSame(1, $validation->result['checks'][0]['actual']);
    }

    #[Test]
    public function fixing_the_check_clears_the_finding(): void
    {
        $this->catalogue();
        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();
        $this->ingestor()->ingestFile($this->path());
        app(ControlValidator::class)->validateAll();

        $this->assertSame(1, Finding::query()->where('status', FindingStatus::Open)->count());

        $xml = str_replace(
            ['2026-11-30T14:05:00Z', '<STATUS>Open</STATUS>'],
            ['2026-12-01T09:00:00Z', '<STATUS>NotAFinding</STATUS>'],
            (string) file_get_contents($this->path())
        );

        $this->ingestor()->ingest($xml, 'ws2022-mini.ckl');
        $run = app(ControlValidator::class)->validateAll();

        $this->assertSame(0, $run->failed);
        $this->assertSame(3, $run->effective);
        $this->assertSame(1, $run->findingsResolved);
        $this->assertSame(0, Finding::query()->where('status', FindingStatus::Open)->count());
    }

    #[Test]
    public function a_rule_scoped_to_one_benchmark_ignores_another(): void
    {
        $this->catalogue();
        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();

        $ingestor = $this->ingestor();
        $ingestor->ingestFile($this->path());

        $rhel = str_replace(
            [
                'Windows Server 2022 Security Technical Implementation Guide',
                '<HOST_NAME>ws2022-01</HOST_NAME>',
                '<HOST_IP>10.0.0.21</HOST_IP>',
            ],
            [
                'Red Hat Enterprise Linux 9 STIG',
                '<HOST_NAME>rhel-01</HOST_NAME>',
                '<HOST_IP>10.0.0.31</HOST_IP>',
            ],
            (string) file_get_contents($this->path())
        );

        $ingestor->ingest($rhel, 'rhel-mini.ckl');

        $this->assertSame(2, EvidenceRecord::query()->count());

        app(ControlValidator::class)->validateAll();

        $si = $this->rule('STIG-SI-10');

        // The Linux record also fails SI-10, but the Windows rule is scoped to
        // the Windows benchmark and must not evaluate it.
        $this->assertSame(
            1,
            ControlValidation::query()->where('rule_id', $si->getKey())->count()
        );

        $this->assertSame(
            'stig:ws2022-01:windows-server-2022-security-technical-implementation-guide:2-1',
            ControlValidation::query()->where('rule_id', $si->getKey())->value('asset_identifier')
        );
    }

    #[Test]
    public function a_control_absent_from_the_benchmark_is_unknown_not_a_pass(): void
    {
        // AT-6 is in the seed but the fixture will not carry it: its only CCI is
        // replaced with an unmapped one, so no AT-6 summary exists.
        config(['stig.cci_file' => null, 'stig.cci_controls' => [
            'CCI-001082' => ['SC-2'],
            'CCI-003796' => ['AT-6'],
        ]]);

        $this->catalogue(['AT-6']);
        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();

        $xml = str_replace('CCI-003796', 'CCI-999999', (string) file_get_contents($this->path()));

        $this->ingestor()->ingest($xml, 'ws2022-mini.ckl');

        $run = app(ControlValidator::class)->validateAll();

        $at = $this->rule('STIG-AT-6');

        $validation = ControlValidation::query()
            ->where('rule_id', $at->getKey())
            ->firstOrFail();

        $this->assertSame(ControlStatus::Unknown, $validation->status);
        $this->assertSame('unknown', $validation->result['checks'][0]['result'] ?? null);
        $this->assertGreaterThan(0, $run->unknown);
    }

    #[Test]
    public function a_scan_result_reaches_the_same_finding_path(): void
    {
        $this->catalogue();
        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();

        $this->ingestor()->ingestXccdfFile(base_path('tests/Fixtures/stig/ws2022-scan.xml'));

        $run = app(ControlValidator::class)->validateAll();

        // Three rules against two scan targets: SI-10 fails on the first host,
        // SC-2 passes on both, AC-9 is not in the scan and stays Unknown.
        $this->assertSame(6, $run->validations);
        $this->assertSame(1, $run->failed);
        $this->assertSame(3, $run->effective);
        $this->assertSame(2, $run->unknown);
        $this->assertSame(1, $run->findingsOpened);

        $this->assertSame('ws2022-scan-01', Finding::query()->sole()->asset?->hostname);
    }

    #[Test]
    public function a_cat_i_failure_raises_a_high_finding(): void
    {
        $this->catalogue();
        $this->artisan('opengrc:stig:rules:import')->assertSuccessful();

        $xml = str_replace(
            '<ATTRIBUTE_DATA>medium</ATTRIBUTE_DATA>',
            '<ATTRIBUTE_DATA>high</ATTRIBUTE_DATA>',
            (string) file_get_contents($this->path())
        );

        $this->ingestor()->ingest($xml, 'ws2022-mini.ckl');

        app(ControlValidator::class)->validateAll();

        $this->assertSame(EvidenceSeverity::High, Finding::query()->sole()->severity);
    }

    private function catalogue(array $extra = []): Standard
    {
        $standard = Standard::factory()->create(['code' => 'NIST-800-53r5']);

        foreach (array_merge(['AC-9', 'SC-2', 'SI-10'], $extra) as $code) {
            Control::factory()->create(['code' => $code, 'standard_id' => $standard->getKey()]);
        }

        return $standard;
    }

    private function rule(string $check): ControlValidationRule
    {
        return ControlValidationRule::query()
            ->where('enabled', true)
            ->get()
            ->firstOrFail(
                fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'check') === $check
            );
    }

    private function ingestor(): StigIngestor
    {
        return app(StigIngestor::class);
    }

    private function path(): string
    {
        return base_path('tests/Fixtures/stig/ws2022-mini.ckl');
    }
}
