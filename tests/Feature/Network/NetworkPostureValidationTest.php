<?php

namespace Tests\Feature\Network;

use App\Enums\ControlStatus;
use App\Enums\FindingStatus;
use App\Models\CanonicalControl;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\Finding;
use App\Models\Standard;
use App\Services\Evidence\ControlValidator;
use App\Services\Network\NetworkConfigBaselineService;
use App\Services\Network\NetworkPostureIngestor;
use App\Services\Scoping\CanonicalOutcomeCoverage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The end-to-end claim: a device fact that misses a control becomes a failed
 * validation and a finding, and fixing the device clears both.
 */
class NetworkPostureValidationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_failing_device_opens_findings_and_drives_the_outcome_to_failed(): void
    {
        $outcome = $this->importedCatalogue();
        app(NetworkPostureIngestor::class)->ingest($this->document());
        $this->approveBaselines();

        $run = app(ControlValidator::class)->validateAll();

        $this->assertSame(28, $run->validations);
        $this->assertSame(13, $run->failed);
        $this->assertSame(15, $run->effective);
        $this->assertSame(13, $run->findingsOpened);
        $this->assertSame(13, Finding::query()->count());

        $failing = Finding::query()
            ->whereHas('asset', fn ($query) => $query->where('hostname', 'edge-fw-02'))
            ->count();

        $this->assertSame(13, $failing);
        $this->assertSame(0, Finding::query()
            ->whereHas('asset', fn ($query) => $query->where('hostname', 'edge-fw-01'))
            ->count());

        $row = $this->rowFor($outcome);

        $this->assertSame('failed', $row['latest_validation_status']);
        $this->assertSame(28, $row['validations']);
    }

    #[Test]
    public function fixing_the_device_resolves_the_findings_and_clears_the_outcome(): void
    {
        $outcome = $this->importedCatalogue();

        $ingestor = app(NetworkPostureIngestor::class);
        $validator = app(ControlValidator::class);

        $ingestor->ingest($this->document());
        $this->approveBaselines();
        $validator->validateAll();

        $this->assertSame(13, Finding::query()->where('status', FindingStatus::Open)->count());

        $document = $this->document();
        $document['capturedAt'] = '2026-12-04T10:00:00Z';
        $document['devices'][1]['lastSeenAt'] = '2026-12-04T09:59:00Z';
        $document['devices'][1]['facts'] = $document['devices'][0]['facts'];

        $ingestor->ingest($document);
        $run = $validator->validateAll();

        $this->assertSame(0, $run->failed);
        $this->assertSame(28, $run->effective);
        $this->assertSame(13, $run->findingsResolved);
        $this->assertSame(0, Finding::query()->where('status', FindingStatus::Open)->count());

        $this->assertSame('effective', $this->rowFor($outcome)['latest_validation_status']);
    }

    #[Test]
    public function an_unreachable_device_is_unknown_and_opens_no_finding(): void
    {
        $this->importedCatalogue();

        $document = $this->document();
        $document['devices'][1]['reachable'] = false;
        unset($document['devices'][1]['facts']);

        app(NetworkPostureIngestor::class)->ingest($document);
        $run = app(ControlValidator::class)->validateAll();

        $this->assertGreaterThan(0, $run->unknown);
        $this->assertSame(0, Finding::query()
            ->whereHas('asset', fn ($query) => $query->where('hostname', 'edge-fw-02'))
            ->count());

        $unknown = ControlValidation::query()
            ->where('asset_identifier', 'network:edge-fw-02')
            ->where('status', ControlStatus::Unknown)
            ->count();

        $this->assertSame(14, $unknown);
    }

    #[Test]
    public function a_changed_config_hash_after_approval_fails_the_baseline_check(): void
    {
        $this->importedCatalogue();

        $ingestor = app(NetworkPostureIngestor::class);
        $validator = app(ControlValidator::class);

        $document = $this->document();
        $ingestor->ingest($document);
        $this->approveBaselines();

        $document['capturedAt'] = now()->addHour()->toIso8601ZuluString();
        $document['devices'][0]['lastSeenAt'] = now()->addHour()->toIso8601ZuluString();
        $document['devices'][0]['config']['hash'] = 'sha256:'.str_repeat('a', 64);

        $ingestor->ingest($document);
        $validator->validateAll();

        $rule = ControlValidationRule::query()
            ->where('enabled', true)
            ->get()
            ->first(fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'check') === 'NET-CFG-001');

        $this->assertNotNull($rule);

        $validation = ControlValidation::query()
            ->where('rule_id', $rule->getKey())
            ->where('asset_identifier', 'network:edge-fw-01')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(ControlStatus::Failed, $validation->status);
        $this->assertTrue($validation->result['checks'][0]['actual']);
    }

    /**
     * Import the standard, link CM-6 to the network hardening outcome, and
     * import the pack. The other controls exist so every check resolves.
     */
    private function importedCatalogue(): CanonicalControl
    {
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

        $this->assertSame(14, ControlValidationRule::query()->where('enabled', true)->count());

        return $outcome;
    }

    private function approveBaselines(): void
    {
        $baselines = app(NetworkConfigBaselineService::class);
        $baselines->approve('edge-fw-01');
        $baselines->approve('edge-fw-02');
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/network-posture/opnsense.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFor(CanonicalControl $outcome): array
    {
        foreach (app(CanonicalOutcomeCoverage::class)->summary() as $row) {
            if ($row['code'] === $outcome->code) {
                return $row;
            }
        }

        $this->fail("No coverage row for {$outcome->code}.");
    }
}
