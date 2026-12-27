<?php

namespace Tests\Feature\Evidence;

use App\Enums\EvidenceSeverity;
use App\Enums\FindingSource;
use App\Enums\FindingStatus;
use App\Models\Finding;
use App\Models\FindingHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FindingHistoryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function creating_and_resolving_a_finding_preserves_each_state(): void
    {
        $finding = $this->finding();
        $first = FindingHistory::query()->sole();

        $this->assertSame(FindingStatus::Open->value, $first->status);
        $this->assertSame('created', $first->metadata['event']);

        $actor = User::factory()->create();
        $this->actingAs($actor);

        $finding->resolve('Firewall rule narrowed.');

        $histories = $finding->histories()->orderBy('id')->get();

        $this->assertCount(2, $histories);
        $this->assertSame(FindingStatus::Resolved->value, $histories[1]->status);
        $this->assertSame('Firewall rule narrowed.', $histories[1]->reason);
        $this->assertSame($actor->getKey(), $histories[1]->changed_by_id);
        $this->assertContains('status', $histories[1]->metadata['changed']);
    }

    #[Test]
    public function accepting_a_risk_records_a_distinct_state(): void
    {
        $finding = $this->finding();

        $finding->acceptRisk('Accepted for 90 days.');

        $latest = $finding->histories()->latest('id')->firstOrFail();

        $this->assertSame(FindingStatus::Accepted->value, $latest->status);
        $this->assertSame(FindingStatus::Accepted->value, $finding->fresh()?->status?->value);
        $this->assertSame(2, $finding->histories()->count());
    }

    #[Test]
    public function finding_history_is_immutable(): void
    {
        $finding = $this->finding();
        $history = FindingHistory::query()->sole();

        try {
            $history->update(['status' => FindingStatus::Resolved->value]);
            $this->fail('A finding history update should be rejected.');
        } catch (LogicException) {
            // expected
        }

        $this->expectException(LogicException::class);

        $history->delete();
    }

    protected function finding(): Finding
    {
        return Finding::create([
            'title' => 'Overly permissive rule',
            'description' => 'The firewall permits unrestricted inter-VLAN traffic.',
            'severity' => EvidenceSeverity::High,
            'status' => FindingStatus::Open,
            'source' => FindingSource::Manual,
            'identified_at' => now(),
        ]);
    }
}
