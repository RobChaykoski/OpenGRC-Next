<?php

namespace Tests\Feature;

use App\Enums\DataExposure;
use App\Enums\UserRole;
use App\Filament\Pages\DataMap;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Control;
use App\Models\DataAsset;
use App\Models\Implementation;
use App\Models\Risk;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Data\DataAssetRisk;
use App\Services\Data\DataMapProjector;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DataMapTest extends TestCase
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
    public function the_data_map_can_be_scoped_to_the_sql_or_catalog_register(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        DataAsset::factory()->create(['code' => 'OM-CATALOG-1234', 'name' => 'Catalog table asset']);
        DataAsset::factory()->create(['code' => 'SQL-SHOP-1234', 'name' => 'SQL compliance database']);

        $this->actingAs($viewer)
            ->get(DataMap::getUrl().'?scope=sql')
            ->assertOk()
            ->assertSee(__('data_map.filters.scope'))
            ->assertSee(__('data_map.filters.scope_sql', ['count' => 1]))
            ->assertSee('SQL compliance database')
            ->assertDontSee('Catalog table asset');
    }

    #[Test]
    public function the_demo_estate_is_available_without_register_rows(): void
    {
        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $this->actingAs($user)
            ->get(DataMap::getUrl())
            ->assertOk()
            ->assertSee('Demo estate')
            ->assertSee('Relationship graph')
            ->assertSee('Flow analytics');
    }

    #[Test]
    public function the_projector_composes_typed_relationships_from_the_register(): void
    {
        $owner = User::factory()->create(['name' => 'Data Owner']);
        $vendor = Vendor::factory()->create(['name' => 'Salesforce']);
        $risk = Risk::factory()->create(['name' => 'Vendor access risk']);
        $implementation = Implementation::factory()->create(['title' => 'Access control programme']);
        $control = Control::factory()->create(['code' => 'AC-2']);
        $implementation->controls()->attach($control->getKey());

        $asset = DataAsset::factory()->create([
            'name' => 'Customer database',
            'owner_id' => $owner->getKey(),
            'sensitivity' => 5,
            'record_count' => 84_000,
            'exposure' => DataExposure::EXTERNAL,
            'regulatory_regimes' => ['pipeda', 'gdpr'],
            'business_criticality' => 5,
        ]);
        $asset->vendors()->attach($vendor->getKey(), ['purpose' => 'CRM']);
        $asset->implementations()->attach($implementation->getKey());
        $asset->risks()->attach($risk->getKey());

        $graph = app(DataMapProjector::class)->forDataAsset($asset);
        $nodeIds = array_column($graph['nodes'], 'id');
        $relations = array_column($graph['edges'], 'relation');

        $center = 'data_asset:'.$asset->getKey();

        $this->assertFalse($graph['demo']);
        $this->assertSame($center, $graph['center']);
        $this->assertContains($center, $nodeIds);
        $this->assertContains('user:'.$owner->getKey(), $nodeIds);
        $this->assertContains('vendor:'.$vendor->getKey(), $nodeIds);
        $this->assertContains('implementation:'.$implementation->getKey(), $nodeIds);
        $this->assertContains('control:'.$control->getKey(), $nodeIds);
        $this->assertContains('standard:'.$control->standard_id, $nodeIds);
        $this->assertContains('risk:'.$risk->getKey(), $nodeIds);

        foreach (['OWNS', 'SHARED_WITH', 'PROTECTED_BY', 'IMPLEMENTS', 'SATISFIES', 'AFFECTED_BY'] as $relation) {
            $this->assertContains($relation, $relations);
        }

        $centerNode = collect($graph['nodes'])->firstWhere('id', $center);
        $expected = app(DataAssetRisk::class)->evaluate($asset);

        $this->assertSame($expected['index'], $centerNode['risk']['index']);
        $this->assertSame($expected['band'], $centerNode['risk']['band']);
    }

    #[Test]
    public function the_demo_projection_is_fixed_and_marks_its_provenance(): void
    {
        $graph = app(DataMapProjector::class)->demo();

        $this->assertTrue($graph['demo']);
        $this->assertSame('CUSTOMER-DB', $graph['center']);
        $this->assertGreaterThan(15, count($graph['nodes']));
        $this->assertGreaterThan(15, count($graph['edges']));

        $types = array_unique(array_column($graph['nodes'], 'type'));
        $this->assertContains('data_asset', $types);
        $this->assertContains('vendor', $types);
        $this->assertContains('control', $types);
        $this->assertContains('framework', $types);
        $this->assertSame(['demo'], array_values(array_unique(array_column($graph['edges'], 'provenance'))));
    }

    #[Test]
    public function the_page_renders_the_selected_data_asset(): void
    {
        $user = User::factory()->create(['role' => UserRole::Viewer]);
        $asset = DataAsset::factory()->create(['name' => 'Contracts archive']);

        $this->actingAs($user)
            ->get(DataMap::getUrl(['asset' => $asset->getKey()]))
            ->assertOk()
            ->assertSee('Contracts archive')
            ->assertDontSee('Demo estate');
    }

    #[Test]
    public function a_guest_cannot_open_the_map(): void
    {
        $this->get(DataMap::getUrl())->assertRedirect();
    }
}
