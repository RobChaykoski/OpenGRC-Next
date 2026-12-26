<?php

namespace Tests\Feature\Evidence;

use App\Enums\EvidenceSeverity;
use App\Enums\FindingSource;
use App\Enums\FindingStatus;
use App\Enums\UserRole;
use App\Filament\Resources\FindingResource;
use App\Filament\Resources\FindingResource\Pages\ListFindings;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Finding;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FindingTriageUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function an_editor_can_set_a_due_date_on_selected_findings(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $finding = $this->finding();

        $this->actingAs($editor);

        Livewire::test(ListFindings::class)
            ->callTableBulkAction('setDueDate', [$finding], ['due_at' => '2026-12-31'])
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified(__('finding.notifications.due_date_set'));

        $this->assertSame('2026-12-31', $finding->refresh()->due_at?->toDateString());
    }

    #[Test]
    public function triage_filters_and_unlinked_asset_label_are_visible(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $this->finding();

        $this->actingAs($viewer)
            ->get(FindingResource::getUrl('index'))
            ->assertOk()
            ->assertSee(__('finding.filters.unassigned'))
            ->assertSee(__('finding.filters.unlinked_asset'))
            ->assertSee(__('finding.table.unlinked_asset'));
    }

    protected function finding(): Finding
    {
        return Finding::create([
            'title' => 'A gap',
            'description' => 'Condition and recommendation.',
            'severity' => EvidenceSeverity::High,
            'status' => FindingStatus::Open,
            'source' => FindingSource::Automated,
            'identified_at' => now(),
        ]);
    }
}
