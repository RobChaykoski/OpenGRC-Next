<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Pages\AccessGovernance;
use App\Filament\Pages\ApiConversations;
use App\Filament\Pages\BeyondBaseline;
use App\Filament\Pages\CrosswalkReport;
use App\Filament\Pages\DataGovernanceReport;
use App\Filament\Pages\DataMap;
use App\Filament\Pages\DataPosture;
use App\Filament\Pages\DlpQuality;
use App\Filament\Pages\ExecutiveAssuranceReport;
use App\Filament\Pages\FrameworkMatrix;
use App\Filament\Pages\MyApprovals;
use App\Filament\Pages\MyAttestations;
use App\Filament\Pages\MyPolicies;
use App\Filament\Pages\OrganizationScope;
use App\Filament\Pages\RiskHeatMap;
use App\Filament\Pages\SecurityArchitecture;
use App\Filament\Pages\SqlCompliance;
use App\Filament\Resources\ApprovalRequestResource;
use App\Filament\Resources\DataAssetResource;
use App\Filament\Resources\DataFlowResource;
use App\Filament\Resources\ImplementationResource;
use App\Filament\Resources\PolicyResource;
use App\Filament\Resources\RiskResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\User;
use App\Support\Evidence\EvidenceTypeLabel;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The custom pages share the command center's hero, cards and actionable
 * empty states. These smoke checks catch a broken layout or an empty page
 * without a next step.
 */
class InterfaceConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
        $this->withoutVite();
    }

    #[Test]
    public function custom_pages_use_the_dashboard_hero_and_keep_their_content(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        foreach ([
            AccessGovernance::class => __('access_governance.title'),
            ApiConversations::class => __('pages.api_conversations.title'),
            DataPosture::class => __('dspm.title'),
            DlpQuality::class => __('pages.detection_quality.title'),
            RiskHeatMap::class => __('pages.risk_heat_map.title'),
            CrosswalkReport::class => __('pages.crosswalk_report.title'),
            OrganizationScope::class => __('scoping.intro.title'),
            SecurityArchitecture::class => __('security_architecture.title'),
            FrameworkMatrix::class => __('assurance.page.title'),
            BeyondBaseline::class => __('beyond_baseline.title'),
            DataMap::class => __('data_map.title'),
            SqlCompliance::class => __('sql_compliance.title'),
            DataGovernanceReport::class => __('data_governance_report.title'),
            ExecutiveAssuranceReport::class => __('executive_assurance.title'),
            MyApprovals::class => __('My approvals'),
            MyAttestations::class => __('My control attestations'),
            MyPolicies::class => __('Policy acknowledgement'),
        ] as $page => $title) {
            $this->actingAs($editor)
                ->get($page::getUrl())
                ->assertOk()
                ->assertSee('bg-slate-900')
                ->assertSee($title);
        }
    }

    #[Test]
    public function empty_custom_pages_offer_a_next_step(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->get(RiskHeatMap::getUrl())
            ->assertOk()
            ->assertSee(__('pages.risk_heat_map.empty_title'))
            ->assertSee(RiskResource::getUrl('create'));

        $this->actingAs($editor)
            ->get(DlpQuality::getUrl())
            ->assertOk()
            ->assertSee(__('pages.detection_quality.empty_title'))
            ->assertSee(route('filament.admin.resources.dlp-findings.index'));

        $this->actingAs($editor)
            ->get(MyPolicies::getUrl())
            ->assertOk()
            ->assertSee(__('pages.my_work.empty_policies'))
            ->assertSee(PolicyResource::getUrl());

        $this->actingAs($editor)
            ->get(MyApprovals::getUrl())
            ->assertOk()
            ->assertSee(__('pages.my_work.empty_approvals'))
            ->assertSee(ApprovalRequestResource::getUrl());

        $this->actingAs($editor)
            ->get(MyAttestations::getUrl())
            ->assertOk()
            ->assertSee(__('pages.my_work.empty_attestations'))
            ->assertSee(ImplementationResource::getUrl());

        $this->actingAs($editor)
            ->get(CrosswalkReport::getUrl())
            ->assertOk()
            ->assertSee(__('pages.crosswalk_report.select_frameworks'));
    }

    #[Test]
    public function resource_index_pages_explain_their_empty_state(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->get(DataAssetResource::getUrl('index'))
            ->assertOk()
            ->assertSee(__('pages.resources.data_asset.empty_heading'));

        $this->actingAs($editor)
            ->get(DataFlowResource::getUrl('index'))
            ->assertOk()
            ->assertSee(__('pages.resources.data_flow.empty_heading'));
    }

    #[Test]
    public function evidence_types_are_given_readable_labels(): void
    {
        $this->assertSame('SCA compliance', EvidenceTypeLabel::label('sca-compliance'));
        $this->assertSame('File integrity monitoring', EvidenceTypeLabel::label('fim-compliance'));
        $this->assertSame('Custom evidence type', EvidenceTypeLabel::label('custom evidence type'));
        $this->assertSame(__('evidence.types.unknown'), EvidenceTypeLabel::label(null));
    }
}
