<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\EvidenceJobStatus;
use App\Enums\EvidenceSeverity;
use App\Enums\EvidenceSourceType;
use App\Enums\FindingSource;
use App\Enums\FindingStatus;
use App\Enums\UserRole;
use App\Filament\Pages\AssuranceOutcome;
use App\Models\CanonicalControl;
use App\Models\Control;
use App\Models\EvidenceJob;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Finding;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AssuranceOutcomeCardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_the_common_control_with_requirements_evidence_and_findings(): void
    {
        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $outcome = CanonicalControl::create([
            'code' => 'CTRL-ACCESS-002',
            'name' => 'Multi-factor authentication',
            'category' => 'Identity',
            'priority' => 1,
        ]);

        $standard = Standard::factory()->create([
            'code' => 'NIST-800-53r5',
            'name' => 'NIST SP 800-53 Rev. 5',
        ]);

        $control = Control::factory()->create([
            'standard_id' => $standard->getKey(),
            'code' => 'IA-2',
            'title' => 'Identification and Authentication',
        ]);

        $outcome->controls()->attach($control->getKey(), ['source' => 'config']);

        $source = EvidenceSource::create([
            'name' => 'Posture client',
            'type' => EvidenceSourceType::Other,
            'enabled' => true,
            'configuration' => [],
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Completed,
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'job_id' => $job->getKey(),
            'external_id' => 'posture:web-01',
            'evidence_type' => 'posture-inventory',
            'status' => ControlStatus::Effective,
            'collected_at' => now(),
            'payload' => ['host' => 'web-01'],
            'payload_sha256' => hash('sha256', 'payload'),
            'idempotency_key' => hash('sha256', 'idempotency'),
            'ingested_at' => now(),
        ]);

        Finding::create([
            'title' => 'MFA gap on guest accounts',
            'description' => 'Guest accounts are not covered by the MFA policy.',
            'severity' => EvidenceSeverity::High,
            'status' => FindingStatus::Open,
            'source' => FindingSource::Manual,
            'control_id' => $control->getKey(),
            'identified_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(AssuranceOutcome::getUrl(['code' => $outcome->code]))
            ->assertOk()
            ->assertSee('CTRL-ACCESS-002')
            ->assertSee('Multi-factor authentication')
            ->assertSee('NIST SP 800-53 Rev. 5')
            ->assertSee('IA-2')
            ->assertSee('MFA gap on guest accounts');
    }

    #[Test]
    public function stale_evidence_is_not_green(): void
    {
        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $outcome = CanonicalControl::create([
            'code' => 'CTRL-LOG-001',
            'name' => 'Logging and monitoring',
            'category' => 'Monitoring',
            'priority' => 1,
            'frequency' => 'daily',
        ]);

        $standard = Standard::factory()->create([
            'code' => 'NIST-800-53r5',
            'name' => 'NIST SP 800-53 Rev. 5',
        ]);

        $control = Control::factory()->create([
            'standard_id' => $standard->getKey(),
            'code' => 'AU-2',
            'title' => 'Event Logging',
        ]);

        $outcome->controls()->attach($control->getKey(), ['source' => 'config']);

        $source = EvidenceSource::create([
            'name' => 'Posture client',
            'type' => EvidenceSourceType::Other,
            'enabled' => true,
            'configuration' => [],
        ]);

        $job = EvidenceJob::create([
            'source_id' => $source->getKey(),
            'status' => EvidenceJobStatus::Completed,
        ]);

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'job_id' => $job->getKey(),
            'external_id' => 'posture:web-02',
            'control_id' => $control->getKey(),
            'evidence_type' => 'posture-inventory',
            'status' => ControlStatus::Effective,
            'collected_at' => now()->subDays(10),
            'payload' => ['host' => 'web-02'],
            'payload_sha256' => hash('sha256', 'stale-payload'),
            'idempotency_key' => hash('sha256', 'stale-idempotency'),
            'ingested_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(AssuranceOutcome::getUrl(['code' => $outcome->code]))
            ->assertOk()
            ->assertSee('Evidence stale')
            ->assertDontSee('Linked + evidenced');
    }

    #[Test]
    public function an_unknown_outcome_is_not_found(): void
    {
        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($user)
            ->get(AssuranceOutcome::getUrl(['code' => 'CTRL-NOPE-999']))
            ->assertNotFound();
    }
}
