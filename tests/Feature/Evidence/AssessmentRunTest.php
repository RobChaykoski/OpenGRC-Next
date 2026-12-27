<?php

namespace Tests\Feature\Evidence;

use App\Enums\AssessmentRunStatus;
use App\Enums\ControlResultEvidenceRole;
use App\Enums\ControlResultFreshness;
use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSeverity;
use App\Enums\EvidenceSourceHealth;
use App\Enums\EvidenceSourceType;
use App\Models\AssessmentRun;
use App\Models\Asset;
use App\Models\Control;
use App\Models\ControlResultEvidence;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Services\Evidence\ControlValidator;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AssessmentRunTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_rule_validation_creates_a_reproducible_run_and_an_evidence_link(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);
        $collectedAt = CarbonImmutable::now()->subMinutes(5)->utc()->startOfSecond();
        $record = $this->ingest($source, $job, $control, $asset, $this->passingPayload(), $collectedAt);

        $result = app(ControlValidator::class)->validateRule($rule);

        $run = AssessmentRun::query()->sole();
        $validation = ControlValidation::query()->sole();
        $link = ControlResultEvidence::query()->sole();

        $this->assertSame($run->getKey(), $result->assessment?->getKey());
        $this->assertSame(AssessmentRunStatus::Completed, $run->execution_status);
        $this->assertSame('rule', $run->profile);
        $this->assertSame($rule->getKey(), $run->scope['rule_id']);
        $this->assertSame(ControlValidator::ENGINE_VERSION, $run->engine_version);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->completed_at);
        $this->assertSame($collectedAt->toDateTimeString(), $run->evidence_cutoff_at?->toDateTimeString());
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $run->input_manifest_hash);
        $this->assertStringStartsWith('sha256:', (string) $run->policy_bundle_version);

        $this->assertSame($run->getKey(), $validation->assessment_run_id);
        $this->assertSame(ControlStatus::Effective, $validation->status);
        $this->assertSame(ControlResultFreshness::Fresh, $validation->freshness_status);

        $this->assertSame($validation->getKey(), $link->control_validation_id);
        $this->assertSame($record->getKey(), $link->evidence_record_id);
        $this->assertSame(ControlResultEvidenceRole::Supports, $link->role);
    }

    #[Test]
    public function freshness_tracks_evidence_age_without_overwriting_the_result(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        $this->ingest(
            $source,
            $job,
            $control,
            $asset,
            $this->passingPayload(),
            CarbonImmutable::now()->subDays(30)->utc(),
        );

        app(ControlValidator::class)->validateRule($rule);

        $validation = ControlValidation::query()->sole();

        $this->assertSame(ControlStatus::Effective, $validation->status);
        $this->assertSame(ControlResultFreshness::Stale, $validation->freshness_status);
    }

    #[Test]
    public function an_unhealthy_source_turns_the_result_unknown_instead_of_passing(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);
        $this->ingest($source, $job, $control, $asset, $this->passingPayload(), CarbonImmutable::now()->subMinutes(5)->utc());
        $source->recordCollectionFailure();

        app(ControlValidator::class)->validateRule($rule);

        $validation = ControlValidation::query()->sole();
        $link = ControlResultEvidence::query()->sole();

        $this->assertSame(ControlStatus::Unknown, $validation->status);
        $this->assertSame(ControlResultFreshness::Stale, $validation->freshness_status);
        $this->assertSame('source unhealthy', $validation->result['reason']);
        $this->assertSame(ControlResultEvidenceRole::Context, $link->role);
        $this->assertSame(0, Finding::query()->count());
    }

    #[Test]
    public function a_stale_source_turns_a_fresh_record_into_an_unknown_result(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);
        $this->ingest($source, $job, $control, $asset, $this->passingPayload(), CarbonImmutable::now()->subMinutes(5)->utc());

        $source->forceFill([
            'health_status' => EvidenceSourceHealth::Healthy,
            'last_attempt_at' => now()->subDays(30),
            'last_successful_at' => now()->subDays(30),
        ])->save();

        app(ControlValidator::class)->validateRule($rule);

        $validation = ControlValidation::query()->sole();

        $this->assertSame(ControlStatus::Unknown, $validation->status);
        $this->assertSame(ControlResultFreshness::Stale, $validation->freshness_status);
        $this->assertSame('source stale', $validation->result['reason']);
    }

    #[Test]
    public function validate_all_records_one_completed_run_for_the_batch(): void
    {
        $control = $this->control('SI-2');
        [$source] = $this->sourceAndJob();
        $rule = $this->rule($control, $source);

        app(ControlValidator::class)->validateAll();

        $run = AssessmentRun::query()->sole();
        $validation = ControlValidation::query()->sole();

        $this->assertSame(AssessmentRunStatus::Completed, $run->execution_status);
        $this->assertSame('all', $run->profile);
        $this->assertSame($run->getKey(), $validation->assessment_run_id);
        $this->assertSame(ControlStatus::Unknown, $validation->status);
        $this->assertSame(ControlResultFreshness::Unknown, $validation->freshness_status);
        $this->assertSame('all', $run->scope['scope']);
        $this->assertSame($rule->getKey(), $validation->rule_id);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $run->input_manifest_hash);
    }

    #[Test]
    public function an_evaluator_error_marks_the_run_partial(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'patch-compliance'],
                'assert' => [
                    ['path' => 'securityUpdates', 'op' => 'bogus', 'value' => 0],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);
        $this->ingest($source, $job, $control, $asset, $this->passingPayload(), CarbonImmutable::now()->subMinutes(5)->utc());

        app(ControlValidator::class)->validateRule($rule);

        $run = AssessmentRun::query()->sole();
        $validation = ControlValidation::query()->sole();

        $this->assertSame(AssessmentRunStatus::Partial, $run->execution_status);
        $this->assertSame(ControlStatus::Unknown, $validation->status);
        $this->assertNotNull($validation->result['error']);
        $this->assertSame(ControlResultEvidenceRole::Context, ControlResultEvidence::query()->sole()->role);
    }

    #[Test]
    public function the_validation_command_records_the_run_and_prints_it(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $this->rule($control, $source);
        $this->ingest($source, $job, $control, $asset, $this->failingPayload(), CarbonImmutable::now()->subMinutes(5)->utc());

        $this->artisan('opengrc:evidence:validate')
            ->expectsOutputToContain('Assessment run')
            ->expectsOutputToContain('Validations written')
            ->assertSuccessful();

        $run = AssessmentRun::query()->sole();

        $this->assertSame(AssessmentRunStatus::Completed, $run->execution_status);
        $this->assertSame(1, $run->validations()->count());
        $this->assertSame(1, Finding::query()->count());
    }

    protected function control(string $code): Control
    {
        return Control::factory()->create(['code' => $code]);
    }

    /**
     * @return array{0: EvidenceSource, 1: EvidenceJob}
     */
    protected function sourceAndJob(): array
    {
        $source = EvidenceSource::create([
            'name' => 'PatchMon',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'configuration' => ['base_url' => 'https://patchmon.test'],
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);

        return [$source, $job];
    }

    protected function asset(string $name): Asset
    {
        return Asset::create([
            'asset_tag' => 'AT-'.Str::upper(Str::random(8)),
            'name' => $name,
        ]);
    }

    protected function rule(Control $control, EvidenceSource $source): ControlValidationRule
    {
        return ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'patch-compliance'],
                'assert' => [
                    ['path' => 'securityUpdates', 'op' => 'eq', 'value' => 0],
                    ['path' => 'criticalUpdates', 'op' => 'eq', 'value' => 0],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function ingest(
        EvidenceSource $source,
        EvidenceJob $job,
        Control $control,
        Asset $asset,
        array $payload,
        CarbonImmutable $collectedAt,
    ): EvidenceRecord {
        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: $asset->name,
            evidenceType: 'patch-compliance',
            status: ControlStatus::Unknown,
            collectedAt: $collectedAt,
            payload: $payload,
            assetIdentifier: $asset->name,
            controlIdentifier: $control->code,
        ));
    }

    /**
     * @return array<string, int>
     */
    protected function passingPayload(): array
    {
        return ['securityUpdates' => 0, 'criticalUpdates' => 0];
    }

    /**
     * @return array<string, int>
     */
    protected function failingPayload(): array
    {
        return ['securityUpdates' => 12, 'criticalUpdates' => 3];
    }
}
