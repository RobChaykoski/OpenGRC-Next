<?php

namespace Tests\Feature\Metrics;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\OutcomeMetricStatus;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Services\Metrics\OutcomeMetricProjector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AwarenessFailureRateTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_combines_completed_campaigns_by_recipients(): void
    {
        $source = $this->source();

        $this->campaign($source, sent: 100, clicked: 10, submitted: 2, completedAt: now()->subDays(20));
        $this->campaign($source, sent: 50, clicked: 8, submitted: 1, completedAt: now()->subDays(10));

        $result = app(OutcomeMetricProjector::class)->forKey('awareness.phishing_failure_rate', force: true);

        $this->assertSame(18, $result->numerator);
        $this->assertSame(150, $result->denominator);
        $this->assertSame(12.0, $result->value);
        $this->assertSame(OutcomeMetricStatus::Action, $result->status);
        $this->assertSame(['gophish'], $result->sourceKeys);
        $this->assertSame(2, $result->breakdown['campaigns']);
    }

    #[Test]
    public function a_running_campaign_is_not_a_completed_measurement(): void
    {
        $source = $this->source();

        $this->campaign($source, sent: 100, clicked: 10, submitted: 2, completedAt: null);

        $result = app(OutcomeMetricProjector::class)->forKey('awareness.phishing_failure_rate', force: true);

        $this->assertSame(OutcomeMetricStatus::Unknown, $result->status);
        $this->assertNull($result->value);
    }

    #[Test]
    public function a_campaign_with_an_error_status_is_excluded(): void
    {
        $source = $this->source();

        $this->campaign($source, sent: 100, clicked: 10, submitted: 2, completedAt: now()->subDays(10), status: 'Error');

        $result = app(OutcomeMetricProjector::class)->forKey('awareness.phishing_failure_rate', force: true);

        $this->assertSame(OutcomeMetricStatus::Unknown, $result->status);
    }

    #[Test]
    public function a_campaign_with_no_recipients_is_not_a_zero(): void
    {
        $source = $this->source();

        $this->campaign($source, sent: 0, clicked: 0, submitted: 0, completedAt: now()->subDays(10));

        $result = app(OutcomeMetricProjector::class)->forKey('awareness.phishing_failure_rate', force: true);

        $this->assertSame(OutcomeMetricStatus::Unknown, $result->status);
        $this->assertNull($result->value);
    }

    private function source(): EvidenceSource
    {
        return EvidenceSource::query()->create([
            'name' => 'Gophish test',
            'type' => EvidenceSourceType::Gophish,
            'enabled' => true,
            'configuration' => [],
        ]);
    }

    private function campaign(
        EvidenceSource $source,
        int $sent,
        int $clicked,
        int $submitted,
        mixed $completedAt,
        string $status = 'Completed',
    ): EvidenceRecord {
        $payload = [
            'source' => 'gophish',
            'campaign' => [
                'id' => random_int(1, 100000),
                'name' => 'Awareness test',
                'status' => $status,
            ],
            'stats' => [
                'total' => $sent,
                'sent' => $sent,
                'opened' => $clicked,
                'clicked' => $clicked,
                'submittedData' => $submitted,
                'emailReported' => 0,
                'error' => 0,
            ],
            'period' => [
                'launchDate' => now()->subDays(30)->toIso8601ZuluString(),
                'completedDate' => $completedAt?->toIso8601ZuluString(),
            ],
            'aggregateOnly' => true,
        ];

        return EvidenceRecord::query()->create([
            'source_id' => $source->getKey(),
            'external_id' => 'gophish:campaign:'.Str::uuid(),
            'evidence_type' => 'awareness-training',
            'status' => ControlStatus::Unknown,
            'collected_at' => now(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
            'idempotency_key' => (string) Str::uuid(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);
    }
}
