<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSeverity;
use App\Enums\EvidenceSourceType;
use App\Enums\FindingSource;
use App\Enums\FindingStatus;
use App\Models\Asset;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\ControlValidationRule;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Models\User;
use App\Services\Evidence\ControlValidator;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContinuousValidationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_failed_validation_opens_one_finding_with_an_owner_and_due_date(): void
    {
        $owner = User::factory()->create();
        $control = $this->control('SI-2', $owner);
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        $this->ingest($source, $job, $control, $asset, $this->failingPayload());

        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(1, $run->validations);
        $this->assertSame(1, $run->failed);
        $this->assertSame(1, $run->findingsOpened);

        $finding = Finding::query()->sole();

        $this->assertSame(FindingStatus::Open, $finding->status);
        $this->assertSame(FindingSource::Automated, $finding->source);
        $this->assertSame(EvidenceSeverity::High, $finding->severity);
        $this->assertSame($control->getKey(), $finding->control_id);
        $this->assertSame($asset->getKey(), $finding->asset_id);
        $this->assertSame($owner->getKey(), $finding->owner_id);
        $this->assertSame(1, $finding->occurrences);
        $this->assertNotNull($finding->due_at);
        $this->assertSame(
            'F-'.str_pad((string) $finding->getKey(), 5, '0', STR_PAD_LEFT),
            $finding->reference(),
        );
        $this->assertMatchesRegularExpression('/^F-\d{5,}$/', $finding->reference());
        $this->assertStringContainsString('securityUpdates', $finding->description);
    }

    #[Test]
    public function evidence_matches_one_asset_by_payload_identity_and_keeps_the_finding_linked(): void
    {
        $control = $this->control('CM-6');
        [$source, $job] = $this->sourceAndJob();
        $asset = Asset::create([
            'asset_tag' => 'NGXPM',
            'name' => 'NGINXProxyManager',
            'hostname' => 'NGXPM',
            'ip_address' => '172.16.16.11',
        ]);

        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'sca-compliance'],
                'assert' => [
                    ['path' => 'agentActive', 'op' => 'eq', 'value' => true],
                    ['path' => 'fail', 'op' => 'eq', 'value' => 0],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);

        $record = app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'wazuh:sca:002',
            evidenceType: 'sca-compliance',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-11-17T09:00:00Z'),
            payload: [
                'source' => 'wazuh',
                'agent' => ['id' => '002', 'name' => 'NGinxPM', 'ip' => '172.16.16.11'],
                'agentActive' => true,
                'fail' => 105,
            ],
            assetIdentifier: 'NGinxPM',
            controlIdentifier: 'CM-6',
        ));

        $this->assertSame($asset->getKey(), $record->asset_id);

        app(ControlValidator::class)->validateRule($rule);

        $finding = Finding::query()->sole();

        $this->assertSame($asset->getKey(), $finding->asset_id);
        $this->assertSame('CM-6: NGINXProxyManager SCA compliance check failed', $finding->title);
    }

    #[Test]
    public function legacy_evidence_without_an_asset_link_still_links_the_finding(): void
    {
        $control = $this->control('SI-3');
        [$source, $job] = $this->sourceAndJob();
        $asset = Asset::create([
            'asset_tag' => 'NGXPM',
            'name' => 'NGINXProxyManager',
            'hostname' => 'NGXPM',
            'ip_address' => '172.16.16.11',
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'job_id' => $job->getKey(),
            'external_id' => 'wazuh:rootcheck:002',
            'asset_id' => null,
            'evidence_type' => 'rootcheck-compliance',
            'status' => ControlStatus::Unknown,
            'collected_at' => CarbonImmutable::parse('2026-11-17T09:00:00Z'),
            'payload' => [
                'source' => 'wazuh',
                'agent' => ['id' => '002', 'name' => 'NGinxPM', 'ip' => '172.16.16.11'],
                'agentActive' => true,
                'outstanding' => 3,
            ],
            'payload_sha256' => hash('sha256', 'legacy-rootcheck-payload'),
            'idempotency_key' => hash('sha256', 'legacy-rootcheck-idempotency'),
            'ingested_at' => now(),
        ]);

        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'rootcheck-compliance'],
                'assert' => [
                    ['path' => 'agentActive', 'op' => 'eq', 'value' => true],
                    ['path' => 'outstanding', 'op' => 'eq', 'value' => 0],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);

        app(ControlValidator::class)->validateRule($rule);

        $finding = Finding::query()->sole();

        $this->assertSame($asset->getKey(), $finding->asset_id);
        $this->assertSame('SI-3: NGINXProxyManager rootcheck check failed', $finding->title);
    }

    #[Test]
    public function a_wazuh_finding_uses_the_agent_name_and_a_readable_evidence_label(): void
    {
        $control = $this->control('CM-6');
        [$source, $job] = $this->sourceAndJob();

        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'sca-compliance'],
                'assert' => [
                    ['path' => 'agentActive', 'op' => 'eq', 'value' => true],
                    ['path' => 'fail', 'op' => 'eq', 'value' => 0],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);

        $payload = [
            'source' => 'wazuh',
            'agent' => ['id' => '008', 'name' => 'Infisical'],
            'agentActive' => true,
            'fail' => 118,
        ];

        app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'wazuh:sca:008',
            evidenceType: 'sca-compliance',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-11-17T09:00:00Z'),
            payload: $payload,
            controlIdentifier: 'CM-6',
        ));

        app(ControlValidator::class)->validateRule($rule);

        $finding = Finding::query()->sole();

        $this->assertSame('CM-6: Infisical SCA compliance check failed', $finding->title);

        // A repeat failure also replaces a legacy raw external-id title.
        $finding->forceFill(['title' => 'CM-6: wazuh:sca:008 sca-compliance check failed'])->save();

        app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'wazuh:sca:008',
            evidenceType: 'sca-compliance',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse('2026-11-18T09:00:00Z'),
            payload: $payload,
            controlIdentifier: 'CM-6',
        ));

        app(ControlValidator::class)->validateRule($rule);

        $this->assertSame('CM-6: Infisical SCA compliance check failed', $finding->refresh()->title);
    }

    #[Test]
    public function a_repeat_failure_updates_the_open_finding_instead_of_creating_another(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        $this->ingest($source, $job, $control, $asset, $this->failingPayload(), '2026-11-17T09:00:00Z');
        app(ControlValidator::class)->validateRule($rule);

        $this->ingest($source, $job, $control, $asset, $this->failingPayload(), '2026-11-18T09:00:00Z');
        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(1, Finding::query()->count());

        $finding = Finding::query()->sole();
        $this->assertSame(2, $finding->occurrences);
        $this->assertSame(1, $run->findingsUpdated);
        $this->assertSame(0, $run->findingsOpened);
    }

    #[Test]
    public function passing_evidence_resolves_the_open_finding_for_that_asset(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        $this->ingest($source, $job, $control, $asset, $this->failingPayload(), '2026-11-17T09:00:00Z');
        app(ControlValidator::class)->validateRule($rule);

        $this->ingest($source, $job, $control, $asset, $this->passingPayload(), '2026-11-18T09:00:00Z');
        $run = app(ControlValidator::class)->validateRule($rule);

        $validation = ControlValidation::query()->latest('id')->firstOrFail();

        $this->assertSame(ControlStatus::Effective, $validation->status);
        $this->assertSame(1, $run->effective);
        $this->assertSame(1, $run->findingsResolved);

        $finding = Finding::query()->sole();
        $this->assertSame(FindingStatus::Resolved, $finding->status);
        $this->assertNotNull($finding->resolved_at);
        $this->assertStringContainsString('passed', (string) $finding->resolution_notes);
    }

    #[Test]
    public function no_evidence_is_unknown_and_opens_no_finding(): void
    {
        $control = $this->control('SI-2');
        [$source] = $this->sourceAndJob();
        $rule = $this->rule($control, $source);

        $run = app(ControlValidator::class)->validateRule($rule);

        $validation = ControlValidation::query()->sole();

        $this->assertSame(1, $run->unknown);
        $this->assertSame(ControlStatus::Unknown, $validation->status);
        $this->assertNull($validation->asset_id);
        $this->assertSame('no evidence', $validation->result['reason']);
        $this->assertSame(0, Finding::query()->count());
    }

    #[Test]
    public function a_fleet_rule_reports_each_asset_separately(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $failing = $this->asset('web-01');
        $passing = $this->asset('web-02');
        $rule = $this->rule($control, $source);

        $this->ingest($source, $job, $control, $failing, $this->failingPayload());
        $this->ingest($source, $job, $control, $passing, $this->passingPayload());

        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(2, $run->validations);
        $this->assertSame(1, $run->failed);
        $this->assertSame(1, $run->effective);
        $this->assertSame(1, $run->findingsOpened);
        $this->assertSame($failing->getKey(), Finding::query()->sole()->asset_id);
    }

    #[Test]
    public function a_rule_with_an_evidence_type_maps_across_controls(): void
    {
        $primary = $this->control('SI-2');
        $other = $this->control('A.8.8');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($primary, $source);

        // The evidence is directly linked to A.8.8; the SI-2 rule still claims it
        // because the rule names the evidence type. This is the crosswalk.
        $this->ingest($source, $job, $other, $asset, $this->failingPayload());

        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(1, $run->failed);
        $this->assertSame($primary->getKey(), ControlValidation::query()->sole()->control_id);
    }

    #[Test]
    public function unmapped_hosts_are_validated_separately_by_external_id(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $rule = $this->rule($control, $source);

        // No Asset rows exist. Both records have asset_id null, but they are
        // different hosts and must not collapse into one fleet validation.
        $this->ingestUnmapped($source, $job, $control, 'patchmon:web-01', $this->failingPayload());
        $this->ingestUnmapped($source, $job, $control, 'patchmon:web-02', $this->passingPayload());

        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(2, $run->validations);
        $this->assertSame(1, $run->failed);
        $this->assertSame(1, $run->effective);
        $this->assertSame(1, $run->findingsOpened);
        $this->assertSame(1, Finding::query()->count());
        $this->assertSame(
            'patchmon:web-01',
            ControlValidation::query()->where('status', ControlStatus::Failed)->sole()->asset_identifier
        );
    }

    #[Test]
    public function a_host_is_one_asset_across_the_register_link(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        // The host reported before an Asset row existed, then reported again
        // after it was registered. Same connector identity, so it is one host.
        $this->ingestUnmapped($source, $job, $control, 'patchmon:web-01', $this->failingPayload(), '2026-11-17T09:00:00Z');
        $this->ingestForAsset($source, $job, $control, $asset, 'patchmon:web-01', $this->passingPayload(), '2026-11-18T09:00:00Z');

        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(1, $run->validations);
        $this->assertSame(1, $run->effective);
        $this->assertSame($asset->getKey(), ControlValidation::query()->sole()->asset_id);
    }

    #[Test]
    public function linking_an_asset_does_not_open_a_second_finding(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        $this->ingestUnmapped($source, $job, $control, 'patchmon:web-01', $this->failingPayload(), '2026-11-17T09:00:00Z');
        app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(1, Finding::query()->count());

        $this->ingestForAsset($source, $job, $control, $asset, 'patchmon:web-01', $this->failingPayload(), '2026-11-18T09:00:00Z');
        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(0, $run->findingsOpened);
        $this->assertSame(1, $run->findingsUpdated);
        $this->assertSame(1, Finding::query()->count());
        $this->assertSame(2, Finding::query()->sole()->occurrences);
    }

    #[Test]
    public function a_status_change_is_recorded_as_drift(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        $this->ingest($source, $job, $control, $asset, $this->passingPayload(), '2026-11-17T09:00:00Z');
        app(ControlValidator::class)->validateRule($rule);

        $this->ingest($source, $job, $control, $asset, $this->failingPayload(), '2026-11-18T09:00:00Z');
        app(ControlValidator::class)->validateRule($rule);

        $latest = ControlValidation::query()->latest('id')->firstOrFail();
        $first = ControlValidation::query()->oldest('id')->firstOrFail();

        $this->assertSame(ControlStatus::Failed, $latest->status);
        $this->assertTrue($latest->result['drift']);
        $this->assertSame('effective', $latest->result['previous_status']);
        $this->assertFalse($first->result['drift']);
    }

    #[Test]
    public function a_rule_only_evaluates_the_evidence_type_it_names(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $rule = $this->rule($control, $source);

        $this->ingest(
            $source,
            $job,
            $control,
            null,
            ['securityUpdates' => 12],
            '2026-11-17T09:00:00Z',
            'identity-posture'
        );

        app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(ControlStatus::Unknown, ControlValidation::query()->sole()->status);
        $this->assertSame(0, Finding::query()->count());
    }

    #[Test]
    public function a_disabled_rule_is_not_evaluated(): void
    {
        $control = $this->control('SI-2');
        [$source] = $this->sourceAndJob();
        $rule = $this->rule($control, $source);
        $rule->forceFill(['enabled' => false])->save();

        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(0, $run->validations);
        $this->assertSame(0, ControlValidation::query()->count());
    }

    #[Test]
    public function the_validation_command_writes_results_and_exits_successfully(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $this->rule($control, $source);
        $this->ingest($source, $job, $control, $asset, $this->failingPayload());

        $this->artisan('opengrc:evidence:validate')
            ->expectsOutputToContain('Validations written')
            ->assertSuccessful();

        $this->assertSame(1, ControlValidation::query()->count());
        $this->assertSame(1, Finding::query()->count());
    }

    #[Test]
    public function age_assertions_use_the_collection_time_not_a_frozen_payload_value(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-27T12:00:00Z'));

        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');

        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'patch-compliance'],
                'assert' => [
                    ['path' => 'reportAgeDays', 'op' => 'lt', 'value' => 2],
                    ['path' => 'evidenceAgeDays', 'op' => 'eq', 'value' => 10],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);

        $this->ingest(
            $source,
            $job,
            $control,
            $asset,
            ['securityUpdates' => 0, 'reportAgeDays' => 0],
            '2026-12-17T12:00:00Z',
        );

        $run = app(ControlValidator::class)->validateRule($rule);
        $validation = ControlValidation::query()->sole();

        $this->assertSame(1, $run->failed);
        $this->assertSame(ControlStatus::Failed, $validation->status);
        $this->assertSame(10, $validation->result['checks'][0]['actual']);
        $this->assertSame(10, $validation->result['checks'][1]['actual']);
        $this->assertSame('failed', $validation->result['checks'][0]['result']);
    }

    #[Test]
    public function it_validates_the_newest_collection_when_records_arrive_out_of_order(): void
    {
        $control = $this->control('SI-2');
        [$source, $job] = $this->sourceAndJob();
        $asset = $this->asset('web-01');
        $rule = $this->rule($control, $source);

        // The newer collection is inserted first; an older measurement arriving
        // later must not replace it just because it has a higher row id.
        $this->ingest($source, $job, $control, $asset, $this->passingPayload(), '2026-12-18T09:00:00Z');
        $this->ingest($source, $job, $control, $asset, $this->failingPayload(), '2026-12-17T09:00:00Z');

        $run = app(ControlValidator::class)->validateRule($rule);

        $this->assertSame(1, $run->effective);
        $this->assertSame(0, $run->failed);
        $this->assertSame(ControlStatus::Effective, ControlValidation::query()->sole()->status);
    }

    protected function control(string $code, ?User $owner = null): Control
    {
        return Control::factory()->create([
            'code' => $code,
            'control_owner_id' => $owner?->getKey(),
        ]);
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
        ?Asset $asset,
        array $payload,
        string $collectedAt = '2026-11-17T09:00:00Z',
        string $evidenceType = 'patch-compliance',
    ): EvidenceRecord {
        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: $asset?->name ?? 'fleet-summary',
            evidenceType: $evidenceType,
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse($collectedAt),
            payload: $payload,
            assetIdentifier: $asset?->name,
            controlIdentifier: $control->code,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function ingestUnmapped(
        EvidenceSource $source,
        EvidenceJob $job,
        Control $control,
        string $externalId,
        array $payload,
        string $collectedAt = '2026-11-17T09:00:00Z',
    ): EvidenceRecord {
        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: $externalId,
            evidenceType: 'patch-compliance',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse($collectedAt),
            payload: $payload,
            assetIdentifier: null,
            controlIdentifier: $control->code,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function ingestForAsset(
        EvidenceSource $source,
        EvidenceJob $job,
        Control $control,
        Asset $asset,
        string $externalId,
        array $payload,
        string $collectedAt = '2026-11-17T09:00:00Z',
    ): EvidenceRecord {
        return app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: $externalId,
            evidenceType: 'patch-compliance',
            status: ControlStatus::Unknown,
            collectedAt: CarbonImmutable::parse($collectedAt),
            payload: $payload,
            assetIdentifier: $asset->name,
            controlIdentifier: $control->code,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function failingPayload(): array
    {
        return ['securityUpdates' => 12, 'criticalUpdates' => 3];
    }

    /**
     * @return array<string, mixed>
     */
    protected function passingPayload(): array
    {
        return ['securityUpdates' => 0, 'criticalUpdates' => 0];
    }
}
