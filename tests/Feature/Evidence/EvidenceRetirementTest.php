<?php

namespace Tests\Feature\Evidence;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSeverity;
use App\Enums\EvidenceSourceType;
use App\Enums\FindingStatus;
use App\Models\Asset;
use App\Models\Control;
use App\Models\ControlValidationRule;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRetirement;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Services\Evidence\ControlValidator;
use App\Services\Evidence\EvidenceIngestor;
use App\Support\Evidence\NormalisedEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EvidenceRetirementTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function retiring_an_external_id_resolves_findings_and_stops_reopening_them(): void
    {
        $control = Control::factory()->create(['code' => 'CM-6']);
        $source = EvidenceSource::create([
            'name' => 'Wazuh',
            'type' => EvidenceSourceType::Wazuh,
            'enabled' => true,
            'configuration' => ['base_url' => 'https://wazuh.test'],
        ]);
        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);
        $asset = Asset::create([
            'asset_tag' => 'AT-OLD',
            'name' => 'Infisical',
            'hostname' => 'Infisical',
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

        app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'wazuh:sca:008',
            evidenceType: 'sca-compliance',
            status: ControlStatus::Failed,
            collectedAt: CarbonImmutable::parse('2026-12-28T09:00:00Z'),
            payload: [
                'source' => 'wazuh',
                'agent' => ['id' => '008', 'name' => 'Infisical'],
                'agentActive' => false,
                'fail' => 118,
            ],
            assetIdentifier: $asset->name,
            controlIdentifier: $control->code,
        ));

        $validator = app(ControlValidator::class);
        $validator->validateRule($rule);

        $finding = Finding::query()->sole();
        $this->assertSame(FindingStatus::Open, $finding->status);

        $code = Artisan::call('opengrc:evidence:retire', [
            'source' => $source->getKey(),
            'external_id' => 'wazuh:sca:008',
            '--reason' => 'Agent 008 was removed with the decommissioned VM.',
        ]);

        $this->assertSame(0, $code);
        $this->assertDatabaseHas('evidence_retirements', [
            'source_id' => $source->getKey(),
            'external_id' => 'wazuh:sca:008',
        ]);
        $this->assertSame(FindingStatus::Resolved, $finding->fresh()->status);
        $this->assertSame(1, EvidenceRecord::query()->count(), 'Historical evidence must remain immutable.');

        $rerun = $validator->validateRule($rule);

        $this->assertSame(0, $rerun->failed);
        $this->assertSame(0, $rerun->findingsOpened);
        $this->assertSame(FindingStatus::Resolved, $finding->fresh()->status);
        $this->assertSame(1, Finding::query()->count());
    }

    #[Test]
    public function restoring_an_external_id_makes_validation_evaluate_history_again(): void
    {
        $control = Control::factory()->create(['code' => 'CM-6']);
        $source = EvidenceSource::create([
            'name' => 'Wazuh',
            'type' => EvidenceSourceType::Wazuh,
            'enabled' => true,
            'configuration' => ['base_url' => 'https://wazuh.test'],
        ]);
        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Queued,
        ]);
        $rule = ControlValidationRule::create([
            'control_id' => $control->getKey(),
            'source_id' => $source->getKey(),
            'definition' => [
                'match' => ['evidence_type' => 'sca-compliance'],
                'assert' => [
                    ['path' => 'agentActive', 'op' => 'eq', 'value' => true],
                ],
            ],
            'severity' => EvidenceSeverity::High,
            'enabled' => true,
            'version' => 1,
        ]);

        app(EvidenceIngestor::class)->ingest($source, $job, new NormalisedEvidence(
            externalId: 'wazuh:sca:009',
            evidenceType: 'sca-compliance',
            status: ControlStatus::Failed,
            collectedAt: CarbonImmutable::parse('2026-12-28T09:00:00Z'),
            payload: ['source' => 'wazuh', 'agent' => ['id' => '009', 'name' => 'trilium'], 'agentActive' => false],
            assetIdentifier: 'trilium',
            controlIdentifier: $control->code,
        ));

        EvidenceRetirement::create([
            'source_id' => $source->getKey(),
            'external_id' => 'wazuh:sca:009',
            'reason' => 'Temporary retirement for the restore-path test.',
            'retired_at' => now(),
        ]);

        app(ControlValidator::class)->validateRule($rule);
        $this->assertSame(0, Finding::query()->count());

        Artisan::call('opengrc:evidence:retire', [
            'source' => $source->getKey(),
            'external_id' => 'wazuh:sca:009',
            '--restore' => true,
        ]);

        app(ControlValidator::class)->validateRule($rule);
        $this->assertSame(1, Finding::query()->where('status', FindingStatus::Open)->count());
    }

    #[Test]
    public function retiring_requires_a_meaningful_reason(): void
    {
        $source = EvidenceSource::create([
            'name' => 'Wazuh',
            'type' => EvidenceSourceType::Wazuh,
            'enabled' => true,
            'configuration' => ['base_url' => 'https://wazuh.test'],
        ]);

        $code = Artisan::call('opengrc:evidence:retire', [
            'source' => $source->getKey(),
            'external_id' => 'wazuh:sca:008',
            '--reason' => 'short',
        ]);

        $this->assertSame(1, $code);
        $this->assertSame(0, EvidenceRetirement::query()->count());
    }
}
