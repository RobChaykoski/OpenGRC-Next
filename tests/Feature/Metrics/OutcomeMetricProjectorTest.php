<?php

namespace Tests\Feature\Metrics;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\OutcomeMetricStatus;
use App\Enums\UserRole;
use App\Filament\Pages\Dashboard;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Asset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Policy;
use App\Models\PolicyAcknowledgement;
use App\Models\User;
use App\Services\Metrics\MetricResult;
use App\Services\Metrics\OutcomeMetricProjector;
use App\Services\Metrics\OutcomeMetricResolver;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The metric layer must be honest about missing and stale sources.
 *
 * A clean zero is a claim. An unknown is the absence of one.
 */
class OutcomeMetricProjectorTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function asset_coverage_is_unknown_without_assets_or_evidence(): void
    {
        $result = app(OutcomeMetricProjector::class)->forKey('assets.coverage', force: true);

        $this->assertSame(OutcomeMetricStatus::Unknown, $result->status);
        $this->assertNull($result->value);
    }

    #[Test]
    public function patch_health_is_unknown_without_patchmon_evidence(): void
    {
        $result = app(OutcomeMetricProjector::class)->forKey('patching.pending', force: true);

        $this->assertSame(OutcomeMetricStatus::Unknown, $result->status);
        $this->assertNull($result->value);
    }

    #[Test]
    public function patch_health_counts_a_required_reboot_as_pending(): void
    {
        $source = EvidenceSource::create([
            'name' => 'PatchMon test',
            'type' => EvidenceSourceType::Patchmon,
            'enabled' => true,
            'configuration' => [],
        ]);

        foreach ([
            ['host-1', true],
            ['host-2', false],
        ] as [$host, $reboot]) {
            Asset::create([
                'asset_tag' => 'AT-'.$host,
                'name' => $host,
            ]);

            $payload = [
                'source' => 'patchmon',
                'host' => ['hostname' => $host],
                'agentReporting' => true,
                'reportStatus' => 'success',
                'reportAgeDays' => 0,
                'securityUpdates' => 0,
                'outdatedPackages' => 0,
                'needsReboot' => $reboot,
            ];

            EvidenceRecord::create([
                'source_id' => $source->getKey(),
                'external_id' => 'patchmon:'.$host,
                'evidence_type' => 'patch-compliance',
                'status' => $reboot ? ControlStatus::Failed : ControlStatus::Effective,
                'collected_at' => now(),
                'payload' => $payload,
                'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
                'idempotency_key' => Str::uuid()->toString(),
                'ingested_at' => now(),
                'created_at' => now(),
            ]);
        }

        $result = app(OutcomeMetricProjector::class)->forKey('patching.pending', force: true);

        $this->assertSame(1, $result->numerator);
        $this->assertSame(2, $result->denominator);
        $this->assertSame(1.0, $result->value);
        $this->assertSame(1, $result->breakdown['needs_reboot']);
        $this->assertSame(OutcomeMetricStatus::Watch, $result->status);
    }

    #[Test]
    public function policy_acceptance_counts_only_the_current_revision(): void
    {
        $policy = Policy::factory()->create([
            'effective_date' => today()->subMonth(),
            'retired_date' => null,
        ]);

        $current = User::factory()->create();
        $stale = User::factory()->create();

        PolicyAcknowledgement::query()->create([
            'policy_id' => $policy->getKey(),
            'user_id' => $current->getKey(),
            'policy_revision' => $policy->currentRevision(),
            'policy_updated_at' => $policy->updated_at,
            'acknowledged_at' => now(),
            'method' => 'web',
        ]);

        PolicyAcknowledgement::query()->create([
            'policy_id' => $policy->getKey(),
            'user_id' => $stale->getKey(),
            'policy_revision' => 'an-older-revision',
            'policy_updated_at' => $policy->updated_at,
            'acknowledged_at' => now()->subDay(),
            'method' => 'web',
        ]);

        $result = app(OutcomeMetricProjector::class)->forKey('governance.policy_acceptance', force: true);

        $this->assertSame(1, $result->numerator);
        $this->assertSame(2, $result->denominator);
        $this->assertSame(50.0, $result->value);
        $this->assertSame(OutcomeMetricStatus::Action, $result->status);

        $this->assertDatabaseHas('outcome_metric_snapshots', [
            'metric_key' => 'governance.policy_acceptance',
            'status' => 'action',
        ]);
    }

    #[Test]
    public function the_projector_applies_the_configured_thresholds(): void
    {
        $metrics = (array) config('outcome_metrics.metrics', []);
        $metrics['test.metric'] = [
            'enabled' => true,
            'domain' => 'test',
            'resolver' => FakeMetricResolver::class,
            'unit' => 'count',
            'comparison' => 'lte',
            'good_at' => 0,
            'watch_at' => 5,
            'freshness_hours' => 24,
        ];
        config(['outcome_metrics.metrics' => $metrics]);

        $projector = app(OutcomeMetricProjector::class);

        $this->app->instance(FakeMetricResolver::class, new FakeMetricResolver(0.0));
        $this->assertSame(OutcomeMetricStatus::Good, $projector->forKey('test.metric', force: true)->status);

        $this->app->instance(FakeMetricResolver::class, new FakeMetricResolver(3.0));
        $this->assertSame(OutcomeMetricStatus::Watch, $projector->forKey('test.metric', force: true)->status);

        $this->app->instance(FakeMetricResolver::class, new FakeMetricResolver(10.0));
        $this->assertSame(OutcomeMetricStatus::Action, $projector->forKey('test.metric', force: true)->status);
    }

    #[Test]
    public function the_dashboard_renders_the_outcome_strip(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);

        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(__('outcomes.title'))
            ->assertSee(__('outcomes.metrics.assets.coverage.label'))
            ->assertSee(__('outcomes.unknown'));
    }

    #[Test]
    public function a_metric_with_no_denominator_is_unknown(): void
    {
        $metrics = (array) config('outcome_metrics.metrics', []);
        $metrics['test.zero'] = [
            'enabled' => true,
            'resolver' => FakeMetricResolver::class,
            'unit' => 'count',
            'comparison' => 'lte',
            'good_at' => 0,
            'watch_at' => 5,
        ];
        config(['outcome_metrics.metrics' => $metrics]);

        $this->app->instance(FakeMetricResolver::class, new FakeMetricResolver(0.0, denominator: 0));

        $result = app(OutcomeMetricProjector::class)->forKey('test.zero', force: true);

        $this->assertSame(OutcomeMetricStatus::Unknown, $result->status);
    }
}

final class FakeMetricResolver implements OutcomeMetricResolver
{
    public function __construct(
        private readonly float $value,
        private readonly int $denominator = 100,
    ) {}

    public function resolve(string $key): MetricResult
    {
        return new MetricResult(
            key: $key,
            value: $this->value,
            numerator: (int) $this->value,
            denominator: $this->denominator,
            status: OutcomeMetricStatus::Unknown,
            asOf: CarbonImmutable::now(),
            sourceKeys: ['internal'],
            breakdown: [],
        );
    }
}
