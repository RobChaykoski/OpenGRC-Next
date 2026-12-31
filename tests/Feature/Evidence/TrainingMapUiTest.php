<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Resources\ControlResource;
use App\Filament\Resources\EvidenceRecordResource;
use App\Models\Control;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use App\Services\Evidence\CyberRange\OpenCyberRangeTrainingMapImporter;
use App\Services\Evidence\EvidenceIngestor;
use App\Services\Training\TrainingMap;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrainingMapUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        config(['opencyberrange.url' => 'https://ocr.test']);
    }

    public function test_the_control_page_shows_the_training_map_with_lab_links(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $this->importFixture();
        $control = Control::query()->where('code', 'SMALLBIZ-01')->sole();

        $this->actingAs($viewer)
            ->get(ControlResource::getUrl('view', ['record' => $control]))
            ->assertOk()
            ->assertSee('Training map')
            ->assertSee('OpenCyberRange proposal')
            ->assertSee('Hash verified')
            ->assertSee('Learn why this matters')
            ->assertSee('SSH User Discovery')
            ->assertSee('https://ocr.test/exercises/linux', false)
            ->assertSee('No training content mapped yet for: Intermediate, Advanced.');
    }

    public function test_the_evidence_page_shows_the_training_map_and_not_the_snapshot_link(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $this->importFixture();
        $record = EvidenceRecord::query()
            ->where('external_id', 'opencyberrange:training-map:SMALLBIZ-01')
            ->sole();

        $this->actingAs($viewer)
            ->get(EvidenceRecordResource::getUrl('view', ['record' => $record]))
            ->assertOk()
            ->assertSee('Training-to-control map')
            ->assertSee('Learn why this matters')
            ->assertSee('https://ocr.test/exercises/linux', false)
            ->assertDontSee('View evidence snapshot');
    }

    public function test_non_training_evidence_does_not_render_the_training_section(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $source = EvidenceSource::create([
            'name' => 'PatchMon',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
        ]);
        $job = EvidenceJob::create(['source_id' => $source->getKey(), 'status' => EvidenceJobStatus::Queued]);
        $record = app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'host-1',
            evidenceType: 'patch-compliance',
            status: ControlStatus::Failed,
            collectedAt: CarbonImmutable::parse('2026-11-17T09:00:00Z'),
            payload: ['securityUpdates' => 2],
        ));

        $this->actingAs($viewer)
            ->get(EvidenceRecordResource::getUrl('view', ['record' => $record]))
            ->assertOk()
            ->assertDontSee('Training-to-control map');
    }

    public function test_training_map_payloads_cannot_inject_arbitrary_links_or_markup(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $control = Control::factory()->create();
        $source = EvidenceSource::create([
            'name' => 'OpenCyberRange',
            'type' => EvidenceSourceType::OpenCyberRange,
            'enabled' => false,
        ]);
        $job = EvidenceJob::create(['source_id' => $source->getKey(), 'status' => EvidenceJobStatus::Queued]);
        $record = app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'opencyberrange:training-map:SMALLBIZ-99',
            evidenceType: OpenCyberRangeTrainingMapImporter::EVIDENCE_TYPE,
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-12-31T09:00:00Z'),
            payload: [
                'source' => 'opencyberrange',
                'schema' => TrainingMap::SCHEMA,
                'map_status' => 'proposal',
                'proposed_by' => 'OpenCyberRange',
                'catalogue_owner' => 'OpenGRC',
                'control' => ['id' => 'SMALLBIZ-99', 'name' => 'Injected', 'goal' => 'Test'],
                'levels' => [
                    'beginner' => [[
                        'slug' => 'evil-lab',
                        'title' => '<script>alert(1)</script>',
                        'track' => 'Web',
                        'minutes' => 10,
                        'deep_link' => 'javascript:alert(1)',
                    ]],
                    'intermediate' => [],
                    'advanced' => [],
                    'expert' => [],
                ],
                'levels_missing' => [],
                'lab_count' => 1,
                'verification' => ['hash_verified' => false, 'confidence' => 'low'],
            ],
            controlIdentifier: $control->code,
        ));

        $map = app(TrainingMap::class)->fromEvidence($record);
        $this->assertNotNull($map);
        $this->assertNull($map['levels']['beginner'][0]['url']);

        $this->actingAs($viewer)
            ->get(ControlResource::getUrl('view', ['record' => $control]))
            ->assertOk()
            ->assertSee('Unverified')
            ->assertDontSee('href="javascript:', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    private function importFixture(): void
    {
        $path = base_path('tests/Fixtures/cyberrange/opengrc-training-map.json');

        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
            '--adopt-controls' => true,
        ])->assertSuccessful();
    }
}
