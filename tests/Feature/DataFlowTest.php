<?php

namespace Tests\Feature;

use App\Enums\DataFlowDirection;
use App\Enums\DataFlowFrequency;
use App\Enums\DataFlowMethod;
use App\Enums\DataFlowProvenance;
use App\Enums\UserRole;
use App\Filament\Resources\DataFlowResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Application;
use App\Models\DataAsset;
use App\Models\DataFlow;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Data\DataMapProjector;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DataFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function a_flow_records_its_endpoints_and_movement(): void
    {
        $asset = DataAsset::factory()->create();
        $source = Application::factory()->create(['name' => 'CRM']);
        $target = Vendor::factory()->create(['name' => 'Salesforce']);

        $flow = DataFlow::create([
            'code' => 'DF-001',
            'name' => 'CRM to Salesforce',
            'data_asset_id' => $asset->getKey(),
            'source_type' => $source::class,
            'source_id' => $source->getKey(),
            'target_type' => $target::class,
            'target_id' => $target->getKey(),
            'direction' => DataFlowDirection::OUTBOUND,
            'method' => DataFlowMethod::API,
            'frequency' => DataFlowFrequency::REAL_TIME,
            'records_per_month' => 24_000,
            'encrypted' => true,
            'provenance' => DataFlowProvenance::DECLARED,
        ]);

        $this->assertSame('CRM', $flow->sourceLabel());
        $this->assertSame('Salesforce', $flow->targetLabel());
        $this->assertTrue($flow->encrypted);
        $this->assertSame(24_000, $flow->records_per_month);
    }

    #[Test]
    public function a_flow_cannot_point_at_an_arbitrary_model(): void
    {
        $this->expectException(ValidationException::class);

        $asset = DataAsset::factory()->create();
        $user = User::factory()->create();

        DataFlow::create([
            'code' => 'DF-BAD',
            'name' => 'Bad flow',
            'data_asset_id' => $asset->getKey(),
            'source_type' => User::class,
            'source_id' => $user->getKey(),
            'target_type' => Vendor::class,
            'target_id' => Vendor::factory()->create()->getKey(),
            'direction' => DataFlowDirection::OUTBOUND,
            'method' => DataFlowMethod::API,
            'frequency' => DataFlowFrequency::DAILY,
            'provenance' => DataFlowProvenance::DECLARED,
        ]);
    }

    #[Test]
    public function a_flow_with_an_unknown_volume_is_not_drawn_as_zero(): void
    {
        $asset = DataAsset::factory()->create();
        $source = Application::factory()->create(['name' => 'CRM']);
        $target = Vendor::factory()->create(['name' => 'Salesforce']);

        DataFlow::create([
            'code' => 'DF-MEASURED',
            'name' => 'Measured flow',
            'data_asset_id' => $asset->getKey(),
            'source_type' => $source::class,
            'source_id' => $source->getKey(),
            'target_type' => $target::class,
            'target_id' => $target->getKey(),
            'direction' => DataFlowDirection::OUTBOUND,
            'method' => DataFlowMethod::API,
            'frequency' => DataFlowFrequency::DAILY,
            'records_per_month' => 48_000,
            'encrypted' => false,
            'provenance' => DataFlowProvenance::DECLARED,
        ]);

        DataFlow::create([
            'code' => 'DF-UNKNOWN',
            'name' => 'Unmeasured flow',
            'data_asset_id' => $asset->getKey(),
            'source_type' => $source::class,
            'source_id' => $source->getKey(),
            'target_type' => $target::class,
            'target_id' => $target->getKey(),
            'direction' => DataFlowDirection::OUTBOUND,
            'method' => DataFlowMethod::EXPORT,
            'frequency' => DataFlowFrequency::AD_HOC,
            'records_per_month' => null,
            'encrypted' => null,
            'provenance' => DataFlowProvenance::DECLARED,
        ]);

        $projector = app(DataMapProjector::class);
        $graph = $projector->forDataAsset($asset);
        $sankey = $projector->flowsForAsset($asset);

        $flowEdges = collect($graph['edges'])->where('relation', 'FLOWS_TO');

        $this->assertCount(2, $flowEdges);
        $this->assertCount(1, $sankey['links']);
        $this->assertSame(48_000, $sankey['links'][0]['value']);
        $this->assertCount(1, $sankey['unknown']);
        $this->assertSame('Unmeasured flow', $sankey['unknown'][0]['name']);
    }

    #[Test]
    public function the_flow_register_renders_for_the_right_roles(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $asset = DataAsset::factory()->create();
        $source = Application::factory()->create(['name' => 'CRM']);
        $target = Vendor::factory()->create(['name' => 'Salesforce']);

        DataFlow::create([
            'code' => 'DF-001',
            'name' => 'CRM to Salesforce',
            'data_asset_id' => $asset->getKey(),
            'source_type' => $source::class,
            'source_id' => $source->getKey(),
            'target_type' => $target::class,
            'target_id' => $target->getKey(),
            'direction' => DataFlowDirection::OUTBOUND,
            'method' => DataFlowMethod::API,
            'frequency' => DataFlowFrequency::DAILY,
            'provenance' => DataFlowProvenance::DECLARED,
        ]);

        $this->actingAs($viewer)
            ->get(DataFlowResource::getUrl('index'))
            ->assertOk()
            ->assertSee('CRM to Salesforce');

        $this->actingAs($viewer)
            ->get(DataFlowResource::getUrl('create'))
            ->assertForbidden();

        $this->actingAs($editor)
            ->get(DataFlowResource::getUrl('create'))
            ->assertOk()
            ->assertSee('Records per month');
    }

    #[Test]
    public function a_guest_cannot_open_the_flow_register(): void
    {
        $this->get(DataFlowResource::getUrl('index'))->assertRedirect();
    }
}
