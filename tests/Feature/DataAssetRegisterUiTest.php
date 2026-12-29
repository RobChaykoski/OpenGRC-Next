<?php

namespace Tests\Feature;

use App\Enums\DataExposure;
use App\Enums\UserRole;
use App\Filament\Resources\DataAssetResource;
use App\Filament\Resources\DataAssetResource\Pages\ListDataAssets;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\DataAsset;
use App\Models\DataClassification;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DataAssetRegisterUiTest extends TestCase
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
    public function the_register_exposes_scope_filters_and_exports(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        DataAsset::factory()->create(['code' => 'OM-CUSTOMER-1234', 'name' => 'catalog.customer']);

        $this->actingAs($viewer)
            ->get(DataAssetResource::getUrl('index'))
            ->assertOk()
            ->assertSee(__('data_asset.filters.unowned'))
            ->assertSee(__('data_asset.filters.unclassified'))
            ->assertSee(__('data_asset.filters.missing_criticality'))
            ->assertSee(__('data_asset.scope.catalog'))
            ->assertSee(__('data_asset.table.scope'));
    }

    #[Test]
    public function an_editor_can_bulk_assign_governance_fields(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $owner = User::factory()->create(['name' => 'Data Owner']);
        $classification = DataClassification::query()->where('code', 'personal_information')->firstOrFail();
        $assets = DataAsset::factory()->count(2)->create([
            'owner_id' => null,
            'classification_id' => null,
            'business_criticality' => null,
        ]);

        $this->actingAs($editor);

        Livewire::test(ListDataAssets::class)
            ->callTableBulkAction('assignOwner', $assets, ['owner_id' => $owner->getKey()])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame(2, DataAsset::query()->where('owner_id', $owner->getKey())->count());

        Livewire::test(ListDataAssets::class)
            ->callTableBulkAction('assignClassification', $assets, ['classification_id' => $classification->getKey()])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame(2, DataAsset::query()->where('classification_id', $classification->getKey())->count());

        Livewire::test(ListDataAssets::class)
            ->callTableBulkAction('setBusinessCriticality', $assets, ['business_criticality' => 4])
            ->callTableBulkAction('setExposure', $assets, ['exposure' => DataExposure::RESTRICTED->value])
            ->callTableBulkAction('setRegulatoryRegimes', $assets, ['regulatory_regimes' => ['gdpr', 'pipeda']])
            ->assertHasNoTableBulkActionErrors();

        foreach ($assets as $asset) {
            $asset->refresh();
            $this->assertSame(4, $asset->business_criticality);
            $this->assertSame(DataExposure::RESTRICTED, $asset->exposure);
            $this->assertSame(['gdpr', 'pipeda'], $asset->regulatory_regimes);
        }
    }
}
