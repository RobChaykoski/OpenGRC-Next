<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\DataExposure;
use App\Enums\UserRole;
use App\Filament\Resources\DataAssetResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Control;
use App\Models\ControlValidation;
use App\Models\DataAsset;
use App\Models\Implementation;
use App\Models\User;
use App\Services\Data\DataAssetRisk;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DataAssetRiskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);
    }

    #[Test]
    public function a_known_dataset_is_scored_transparently(): void
    {
        $asset = DataAsset::factory()->create([
            'name' => 'HR employee database',
            'sensitivity' => 5,
            'record_count' => 12_500,
            'exposure' => DataExposure::RESTRICTED,
            'regulatory_regimes' => ['pipeda', 'gdpr', 'hipaa', 'pci_dss', 'phipa'],
            'business_criticality' => 5,
        ]);

        $risk = app(DataAssetRisk::class)->evaluate($asset);

        $this->assertSame(4.7, $risk['impact']);
        $this->assertSame(2, $risk['exposure']);
        $this->assertSame(76, $risk['index']);
        $this->assertSame('elevated', $risk['band']);
        $this->assertSame([], $risk['missing']);
        $this->assertSame([
            'sensitivity' => 5,
            'volume' => 3,
            'regulatory' => 5,
            'business' => 5,
        ], $risk['factors']);
    }

    #[Test]
    public function a_missing_factor_produces_unknown_not_a_low_score(): void
    {
        $asset = DataAsset::factory()->create([
            'sensitivity' => 5,
            'record_count' => null,
            'exposure' => DataExposure::RESTRICTED,
            'regulatory_regimes' => ['pipeda'],
            'business_criticality' => 5,
        ]);

        $risk = app(DataAssetRisk::class)->evaluate($asset);

        $this->assertNull($risk['index']);
        $this->assertSame('unknown', $risk['band']);
        $this->assertSame(['record_count'], $risk['missing']);
    }

    #[Test]
    public function an_unknown_exposure_is_not_a_restricted_one(): void
    {
        $asset = DataAsset::factory()->create([
            'exposure' => DataExposure::UNKNOWN,
            'regulatory_regimes' => [],
        ]);

        $risk = app(DataAssetRisk::class)->evaluate($asset);

        $this->assertNull($risk['exposure']);
        $this->assertNull($risk['index']);
        $this->assertContains('exposure', $risk['missing']);
    }

    #[Test]
    public function no_regimes_is_none_but_null_is_unknown(): void
    {
        $risk = app(DataAssetRisk::class);

        $this->assertSame(1, $risk->regulatoryBand([]));
        $this->assertNull($risk->regulatoryBand(null));
        $this->assertSame(5, $risk->regulatoryBand(['a', 'b', 'c', 'd', 'e']));
    }

    #[Test]
    public function volume_bands_use_stated_boundaries(): void
    {
        $risk = app(DataAssetRisk::class);

        $this->assertNull($risk->volumeBand(null));
        $this->assertSame(1, $risk->volumeBand(0));
        $this->assertSame(1, $risk->volumeBand(999));
        $this->assertSame(2, $risk->volumeBand(1_000));
        $this->assertSame(3, $risk->volumeBand(10_000));
        $this->assertSame(4, $risk->volumeBand(100_000));
        $this->assertSame(5, $risk->volumeBand(1_000_000));
    }

    #[Test]
    public function control_coverage_uses_the_latest_validation_per_control(): void
    {
        $asset = DataAsset::factory()->create();
        $implementation = Implementation::factory()->create();
        $second = Implementation::factory()->create();

        $effective = Control::factory()->create();
        $failed = Control::factory()->create();
        $unknown = Control::factory()->create();

        $implementation->controls()->attach([$effective->getKey(), $failed->getKey()]);
        $second->controls()->attach([$effective->getKey(), $unknown->getKey()]);
        $asset->implementations()->attach([$implementation->getKey(), $second->getKey()]);

        ControlValidation::create([
            'control_id' => $effective->getKey(),
            'status' => ControlStatus::Effective,
            'evaluated_at' => now()->subDay(),
        ]);
        ControlValidation::create([
            'control_id' => $effective->getKey(),
            'status' => ControlStatus::Failed,
            'evaluated_at' => now()->subDays(10),
        ]);
        ControlValidation::create([
            'control_id' => $failed->getKey(),
            'status' => ControlStatus::Failed,
            'evaluated_at' => now()->subDay(),
        ]);

        $coverage = app(DataAssetRisk::class)->controlCoverage($asset);

        $this->assertSame(3, $coverage['total']);
        $this->assertSame(1, $coverage['effective']);
        $this->assertSame(1, $coverage['failed']);
        $this->assertSame(1, $coverage['unknown']);
        $this->assertSame(33, $coverage['coverage']);
    }

    #[Test]
    public function no_linked_controls_means_coverage_is_unknown(): void
    {
        $asset = DataAsset::factory()->create();

        $coverage = app(DataAssetRisk::class)->controlCoverage($asset);

        $this->assertSame(0, $coverage['total']);
        $this->assertNull($coverage['coverage']);
    }

    #[Test]
    public function the_view_page_shows_the_score_and_its_missing_factors(): void
    {
        $user = User::factory()->create(['role' => UserRole::Viewer]);

        $scored = DataAsset::factory()->create([
            'name' => 'Customer database',
            'sensitivity' => 5,
            'record_count' => 84_000,
            'exposure' => DataExposure::EXTERNAL,
            'regulatory_regimes' => ['pipeda', 'gdpr'],
            'business_criticality' => 5,
        ]);

        $this->actingAs($user)
            ->get(DataAssetResource::getUrl('view', ['record' => $scored]))
            ->assertOk()
            ->assertSee('Customer database')
            ->assertSee('Data risk')
            ->assertSee('Control coverage');

        $unknown = DataAsset::factory()->create([
            'name' => 'Contracts archive',
            'record_count' => null,
        ]);

        $this->actingAs($user)
            ->get(DataAssetResource::getUrl('view', ['record' => $unknown]))
            ->assertOk()
            ->assertSee('Missing factors')
            ->assertSee('Record count');
    }

    #[Test]
    public function the_list_and_create_pages_render_for_the_right_roles(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        DataAsset::factory()->create(['name' => 'Customer database']);

        $this->actingAs($viewer)
            ->get(DataAssetResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Customer database')
            ->assertSee('Data risk');

        $this->actingAs($viewer)
            ->get(DataAssetResource::getUrl('create'))
            ->assertForbidden();

        $this->actingAs($editor)
            ->get(DataAssetResource::getUrl('create'))
            ->assertOk()
            ->assertSee('Sensitivity')
            ->assertSee('Record count');
    }

    #[Test]
    public function a_guest_cannot_open_the_register(): void
    {
        $this->get(DataAssetResource::getUrl('index'))->assertRedirect();
    }
}
