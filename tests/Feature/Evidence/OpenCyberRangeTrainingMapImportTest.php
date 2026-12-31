<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\StandardStatus;
use App\Models\Control;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Standard;
use App\Services\Evidence\CyberRange\OpenCyberRangeTrainingMapImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use JsonException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpenCyberRangeTrainingMapImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_imports_the_map_adopts_draft_controls_and_links_evidence(): void
    {
        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
            '--adopt-controls' => true,
        ])->assertSuccessful();

        $source = EvidenceSource::query()->sole();
        $standard = Standard::query()->sole();

        $this->assertSame(EvidenceSourceType::OpenCyberRange, $source->type);
        $this->assertFalse($source->enabled);
        $this->assertSame(OpenCyberRangeTrainingMapImporter::STANDARD_CODE, $standard->code);
        $this->assertSame(StandardStatus::DRAFT, $standard->status);
        $this->assertSame(2, $standard->controls()->count());

        $control = Control::query()->where('code', 'SMALLBIZ-01')->sole();
        $this->assertSame($standard->getKey(), $control->standard_id);
        $this->assertSame('Account Security', $control->title);

        $records = EvidenceRecord::query()->orderBy('external_id')->get();
        $this->assertCount(2, $records);
        $this->assertSame($control->getKey(), $records->first()->control_id);
        $this->assertSame(OpenCyberRangeTrainingMapImporter::EVIDENCE_TYPE, $records->first()->evidence_type);
        $this->assertSame(ControlStatus::Unknown, $records->first()->status);
        $this->assertSame('opencyberrange:training-map:SMALLBIZ-01', $records->first()->external_id);
        $this->assertSame('Account Security', $records->first()->payload['control']['name']);
        $this->assertSame('linux-2-2-ssh-user-discovery', $records->first()->payload['levels']['beginner'][0]['slug']);
        $this->assertSame(1, $records->first()->payload['lab_count']);
        $this->assertTrue($records->first()->payload['verification']['hash_verified']);
        $this->assertSame('medium', $records->first()->payload['verification']['confidence']);
        $this->assertSame($this->fixtureHash(), $records->first()->payload['verification']['file_sha256']);

        $job = EvidenceJob::query()->sole();
        $this->assertSame(EvidenceJobStatus::Completed, $job->status);
        $this->assertSame(2, $job->records_seen);
        $this->assertSame(2, $job->records_created);
        $this->assertSame(0, $job->records_failed);
    }

    #[Test]
    public function importing_the_same_file_twice_is_a_duplicate(): void
    {
        $this->importFixture(['--adopt-controls' => true]);
        $this->importFixture(['--adopt-controls' => true]);

        $this->assertSame(2, EvidenceRecord::query()->count());
        $this->assertSame(2, EvidenceJob::query()->latest('id')->first()?->records_duplicate);
    }

    #[Test]
    public function a_changed_map_creates_new_evidence_snapshots(): void
    {
        $this->importFixture(['--adopt-controls' => true]);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());

        $map = $this->fixture();
        $map['controls'][0]['goal'] = 'Updated goal from the range export.';
        $path = $this->temporaryMap($map);

        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
        ])->assertSuccessful();

        $this->assertSame(4, EvidenceRecord::query()->count());
        $this->assertSame(1, EvidenceRecord::query()
            ->where('payload->control->goal', 'Updated goal from the range export.')
            ->count());
    }

    #[Test]
    public function existing_controls_are_never_overwritten(): void
    {
        $control = Control::factory()->create([
            'code' => 'SMALLBIZ-01',
            'title' => 'Human-owned title',
            'description' => 'Human-owned description',
        ]);

        $this->importFixture(['--adopt-controls' => true]);

        $control->refresh();

        $this->assertSame('Human-owned title', $control->title);
        $this->assertSame('Human-owned description', $control->description);
        $this->assertSame(2, Control::query()->count());
        $this->assertSame($control->getKey(), EvidenceRecord::query()
            ->where('external_id', 'opencyberrange:training-map:SMALLBIZ-01')
            ->sole()
            ->control_id);
    }

    #[Test]
    public function a_wrong_hash_is_rejected_without_writing_anything(): void
    {
        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $this->fixturePath(),
            '--sha256' => str_repeat('a', 64),
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
        $this->assertSame(0, Standard::query()->count());
        $this->assertSame(0, Control::query()->count());
    }

    #[Test]
    public function an_unhashed_map_requires_an_explicit_opt_out(): void
    {
        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $this->fixturePath(),
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());

        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $this->fixturePath(),
            '--allow-unhashed' => true,
            '--adopt-controls' => true,
        ])->assertSuccessful();

        $record = EvidenceRecord::query()->firstOrFail();
        $this->assertFalse($record->payload['verification']['hash_verified']);
        $this->assertSame('low', $record->payload['verification']['confidence']);
    }

    #[Test]
    public function a_dry_run_validates_without_writing(): void
    {
        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
            '--adopt-controls' => true,
            '--dry-run' => true,
            '--json' => true,
        ])->assertSuccessful();

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
        $this->assertSame(0, Standard::query()->count());
        $this->assertSame(0, Control::query()->count());
    }

    #[Test]
    public function a_boundary_that_does_not_explicitly_exclude_learner_rows_is_rejected(): void
    {
        $map = $this->fixture();
        $map['boundary']['contains_learner_rows'] = true;
        $path = $this->temporaryMap($map);

        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
            '--adopt-controls' => true,
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
        $this->assertSame(0, Standard::query()->count());
    }

    #[Test]
    public function a_map_containing_a_flag_pattern_is_rejected(): void
    {
        $map = $this->fixture();
        $map['controls'][0]['goal'] = 'Leaked OCR{not-a-real-flag}';
        $path = $this->temporaryMap($map);

        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
            '--adopt-controls' => true,
        ])->assertFailed();

        $this->assertSame(0, EvidenceRecord::query()->count());
        $this->assertSame(0, EvidenceSource::query()->count());
    }

    #[Test]
    public function unexpected_input_fields_are_not_copied_into_the_evidence_payload(): void
    {
        $map = $this->fixture();
        $map['controls'][0]['learner_rows'] = [['email' => 'learner@example.test']];
        $map['controls'][0]['levels']['beginner'][0]['answer_key'] = 'must-not-be-stored';
        $path = $this->temporaryMap($map);

        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $path,
            '--sha256' => (string) hash_file('sha256', $path),
            '--adopt-controls' => true,
        ])->assertSuccessful();

        $encoded = (string) json_encode(EvidenceRecord::query()->where('external_id', 'opencyberrange:training-map:SMALLBIZ-01')->sole()->payload);

        $this->assertStringNotContainsString('learner@example.test', $encoded);
        $this->assertStringNotContainsString('must-not-be-stored', $encoded);
        $this->assertStringNotContainsString('answer_key', $encoded);
    }

    #[Test]
    public function without_adoption_missing_controls_are_reported_and_evidence_stays_unlinked(): void
    {
        $this->artisan('opengrc:cyberrange:training-map', [
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
            '--json' => true,
        ])->assertSuccessful();

        $this->assertSame(0, Standard::query()->count());
        $this->assertSame(2, EvidenceRecord::query()->whereNull('control_id')->count());
    }

    private function importFixture(array $options = []): void
    {
        $this->artisan('opengrc:cyberrange:training-map', array_merge([
            'path' => $this->fixturePath(),
            '--sha256' => $this->fixtureHash(),
        ], $options))->assertSuccessful();
    }

    private function fixturePath(): string
    {
        return base_path('tests/Fixtures/cyberrange/opengrc-training-map.json');
    }

    private function fixtureHash(): string
    {
        return (string) hash_file('sha256', $this->fixturePath());
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        try {
            $decoded = json_decode((string) file_get_contents($this->fixturePath()), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->fail('The training map fixture is not valid JSON: '.$exception->getMessage());
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $map
     */
    private function temporaryMap(array $map): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ocr-training-map-');

        if ($path === false) {
            $this->fail('Could not create a temporary training-map file.');
        }

        file_put_contents($path, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
