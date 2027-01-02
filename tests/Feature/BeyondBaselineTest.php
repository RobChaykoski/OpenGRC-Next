<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\BeyondBaseline;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\CanonicalControl;
use App\Models\CanonicalFramework;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceJob;
use App\Models\EvidenceSource;
use App\Models\User;
use App\Services\Assurance\BeyondBaselineReport;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BeyondBaselineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
        $this->withoutVite();
    }

    #[Test]
    public function it_highlights_only_fresh_automated_monitored_and_passing_outcomes(): void
    {
        $beyond = $this->outcome('CTRL-ACCESS-001', 'Least-privilege access control');
        $manual = $this->outcome('CTRL-GOV-001', 'Governance and policy framework');
        $failing = $this->outcome('CTRL-VULN-001', 'Technical vulnerability and patch management');

        $framework = $this->framework('test_framework', 'Test framework', [$beyond, $manual, $failing]);
        $this->framework('other_framework', 'Other framework', [$beyond]);
        $this->framework('third_framework', 'Third framework', [$beyond]);

        $beyondControl = Control::factory()->create(['code' => 'AC-2']);
        $beyondControl->canonicalOutcomes()->attach($beyond->getKey());
        ControlValidationRule::create([
            'control_id' => $beyondControl->getKey(),
            'definition' => [],
            'enabled' => true,
        ]);
        ControlValidation::create([
            'control_id' => $beyondControl->getKey(),
            'status' => ControlStatus::Effective,
            'evaluated_at' => now(),
        ]);
        $this->evidenceFor($beyondControl, 'AC-2', EvidenceSourceType::Wazuh, 'behaviour-detection-validation');
        $this->evidenceFor($beyondControl, 'AC-2', EvidenceSourceType::Gophish, 'awareness-training');

        $manualControl = Control::factory()->create(['code' => 'GV-1']);
        $manualControl->canonicalOutcomes()->attach($manual->getKey());
        $this->evidenceFor($manualControl, 'GV-1', EvidenceSourceType::Other, 'test');

        $failingControl = Control::factory()->create(['code' => 'RA-5']);
        $failingControl->canonicalOutcomes()->attach($failing->getKey());
        ControlValidationRule::create([
            'control_id' => $failingControl->getKey(),
            'definition' => [],
            'enabled' => true,
        ]);
        ControlValidation::create([
            'control_id' => $failingControl->getKey(),
            'status' => ControlStatus::Failed,
            'evaluated_at' => now(),
        ]);
        $this->evidenceFor($failingControl, 'RA-5', EvidenceSourceType::Wazuh, 'sca-compliance');

        $report = app(BeyondBaselineReport::class)->forFramework('test_framework');

        $this->assertSame(3, $report['outcomes']);
        $this->assertSame(1, $report['counts']['beyond_baseline']);
        $this->assertSame(1, $report['counts']['validated']);
        $this->assertSame(2, $report['counts']['automated']);
        $this->assertSame(2, $report['counts']['monitored']);
        $this->assertSame(33.3, $report['coverage_percent']);
        $this->assertCount(1, $report['entries']);

        $entry = $report['entries'][0];
        $this->assertSame('CTRL-ACCESS-001', $entry['code']);
        $this->assertSame(2, $entry['sources']);
        $this->assertSame(2, $entry['types']);
        $this->assertSame(3, $entry['framework_count']);
        $this->assertEqualsCanonicalizing(
            ['validated', 'automated', 'monitored', 'multi_source', 'multi_framework', 'tested'],
            $entry['signals'],
        );

        // The selected framework sees all three outcomes; the other frameworks
        // share the same highlighted outcome.
        $this->assertSame(1, app(BeyondBaselineReport::class)->forFramework('other_framework')['counts']['beyond_baseline']);
        $this->assertNotNull($framework);
    }

    #[Test]
    public function it_excludes_stale_evidence_from_the_highlight(): void
    {
        $stale = $this->outcome('CTRL-LOG-001', 'Logging, monitoring, and detection');
        $stale->update(['frequency' => 'weekly']);
        $this->framework('test_framework', 'Test framework', [$stale]);

        $control = Control::factory()->create(['code' => 'AU-2']);
        $control->canonicalOutcomes()->attach($stale->getKey());
        ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'definition' => [],
            'enabled' => true,
        ]);
        ControlValidation::create([
            'control_id' => $control->getKey(),
            'status' => ControlStatus::Effective,
            'evaluated_at' => CarbonImmutable::now()->subDays(90),
        ]);
        $this->evidenceFor($control, 'AU-2', EvidenceSourceType::Wazuh, 'detection-coverage', CarbonImmutable::now()->subDays(90));

        $report = app(BeyondBaselineReport::class)->forFramework('test_framework');

        $this->assertSame(0, $report['counts']['beyond_baseline']);
        $this->assertSame([], $report['entries']);
    }

    #[Test]
    public function a_viewer_can_open_the_beyond_baseline_page(): void
    {
        $beyond = $this->outcome('CTRL-ACCESS-001', 'Least-privilege access control');
        $this->framework('test_framework', 'Test framework', [$beyond]);

        $control = Control::factory()->create(['code' => 'AC-2']);
        $control->canonicalOutcomes()->attach($beyond->getKey());
        ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'definition' => [],
            'enabled' => true,
        ]);
        ControlValidation::create([
            'control_id' => $control->getKey(),
            'status' => ControlStatus::Effective,
            'evaluated_at' => now(),
        ]);
        $this->evidenceFor($control, 'AC-2', EvidenceSourceType::Wazuh, 'sca-baseline');

        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($viewer)
            ->get(BeyondBaseline::getUrl(['framework' => 'test_framework']))
            ->assertOk()
            ->assertSee(__('beyond_baseline.title'))
            ->assertSee('CTRL-ACCESS-001')
            ->assertSee(__('beyond_baseline.signals.validated'))
            ->assertSee(__('beyond_baseline.disclaimer'));
    }

    #[Test]
    public function switching_framework_updates_the_highlight(): void
    {
        $first = $this->outcome('CTRL-ACCESS-001', 'Least-privilege access control');
        $second = $this->outcome('CTRL-TRAIN-001', 'Security and privacy awareness');
        $this->framework('aaa_framework', 'A framework', [$first]);
        $this->framework('zzz_framework', 'Z framework', [$second]);

        Livewire::actingAs(User::factory()->create(['role' => UserRole::Viewer]))
            ->test(BeyondBaseline::class)
            ->assertSee('aaa_framework', false)
            ->set('framework', 'zzz_framework')
            ->assertSee(__('beyond_baseline.no_entries.heading'));
    }

    #[Test]
    public function without_a_catalogue_the_page_offers_the_matrix_as_a_next_step(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Viewer]))
            ->get(BeyondBaseline::getUrl())
            ->assertOk()
            ->assertSee(__('beyond_baseline.empty.heading'))
            ->assertSee(__('beyond_baseline.empty.action'));
    }

    private function outcome(string $code, string $name): CanonicalControl
    {
        return CanonicalControl::create([
            'code' => $code,
            'name' => $name,
            'priority' => 1,
        ]);
    }

    /**
     * @param  array<int, CanonicalControl>  $outcomes
     */
    private function framework(string $code, string $name, array $outcomes): CanonicalFramework
    {
        $framework = CanonicalFramework::create([
            'code' => $code,
            'name' => $name,
            'priority' => 1,
        ]);

        $framework->controls()->attach(array_map(
            fn (CanonicalControl $outcome): int => $outcome->getKey(),
            $outcomes
        ));

        return $framework;
    }

    private function evidenceFor(
        Control $control,
        string $controlIdentifier,
        EvidenceSourceType $type,
        string $evidenceType,
        ?CarbonImmutable $collectedAt = null,
    ): void {
        $source = EvidenceSource::firstOrCreate(
            ['name' => 'Source '.$type->value],
            [
                'type' => $type,
                'enabled' => true,
                'configuration' => [],
            ],
        );

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        app(EvidenceIngestor::class)->ingest(
            $source,
            $job,
            new NormalisedEvidence(
                externalId: 'unit-'.uniqid(),
                evidenceType: $evidenceType,
                status: ControlStatus::Unknown,
                collectedAt: $collectedAt ?? CarbonImmutable::now(),
                payload: ['check' => 'ok'],
                controlIdentifier: $controlIdentifier,
            ),
        );
    }
}
