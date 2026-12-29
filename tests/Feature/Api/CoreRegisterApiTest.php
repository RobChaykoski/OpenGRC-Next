<?php

namespace Tests\Feature\Api;

use App\Enums\Applicability;
use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Enums\Effectiveness;
use App\Enums\RiskStatus;
use App\Enums\StandardStatus;
use App\Enums\UserRole;
use App\Enums\VendorRiskRating;
use App\Enums\VendorStatus;
use App\Models\Application;
use App\Models\Asset;
use App\Models\Control;
use App\Models\Risk;
use App\Models\Standard;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CoreRegisterApiTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function standards_can_be_searched_sorted_created_and_updated_by_name(): void
    {
        $alpha = Standard::factory()->create(['code' => 'ALPHA', 'name' => 'Alpha Framework']);
        Standard::factory()->create(['code' => 'BETA', 'name' => 'Beta Framework']);

        $this->withToken($this->token())
            ->getJson('/api/standards?search=Alpha&sort=name&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $alpha->getKey())
            ->assertJsonPath('data.0.name', 'Alpha Framework');

        $this->withToken($this->token())
            ->postJson('/api/standards', [
                'code' => 'TEST-STD',
                'name' => 'Test Framework',
                'authority' => 'Test Authority',
                'description' => 'A framework for API testing.',
                'status' => StandardStatus::DRAFT->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Test Framework')
            ->assertJsonPath('data.authority', 'Test Authority');

        $this->assertDatabaseHas('standards', ['code' => 'TEST-STD', 'name' => 'Test Framework']);

        $this->withToken($this->token())
            ->putJson('/api/standards/'.$alpha->getKey(), [
                'name' => 'Alpha Framework Revised',
                'authority' => 'Test Authority',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Alpha Framework Revised');
    }

    #[Test]
    public function controls_can_be_searched_sorted_created_and_updated_with_real_columns(): void
    {
        $standard = Standard::factory()->create(['code' => 'TEST-STD', 'name' => 'Test Standard']);
        $control = Control::factory()->create([
            'standard_id' => $standard->getKey(),
            'code' => 'AC-2',
            'title' => 'Account Management',
            'applicability' => Applicability::APPLICABLE->value,
        ]);

        $this->withToken($this->token())
            ->getJson('/api/controls?search=AC-2&sort=code&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $control->getKey())
            ->assertJsonPath('data.0.code', 'AC-2');

        $this->withToken($this->token())
            ->postJson('/api/controls', [
                'standard_id' => $standard->getKey(),
                'code' => 'CM-6',
                'title' => 'Configuration Settings',
                'description' => 'Configure systems securely.',
                'applicability' => Applicability::APPLICABLE->value,
                'effectiveness' => Effectiveness::UNKNOWN->value,
                'type' => ControlType::OTHER->value,
                'category' => ControlCategory::UNKNOWN->value,
                'enforcement' => ControlEnforcementCategory::MANDATORY->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'CM-6')
            ->assertJsonPath('data.applicability', Applicability::APPLICABLE->value);

        $this->assertDatabaseHas('controls', [
            'standard_id' => $standard->getKey(),
            'code' => 'CM-6',
            'title' => 'Configuration Settings',
        ]);

        $this->withToken($this->token())
            ->putJson('/api/controls/'.$control->getKey(), [
                'applicability' => Applicability::PARTIALLYAPPLICABLE->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.applicability', Applicability::PARTIALLYAPPLICABLE->value);
    }

    #[Test]
    public function risks_use_the_current_model_fields_and_compute_derived_scores(): void
    {
        $owner = User::factory()->create();

        $this->withToken($this->token())
            ->postJson('/api/risks', [
                'code' => 'RISK-001',
                'name' => 'Backup failure',
                'description' => 'Backups may not restore.',
                'status' => RiskStatus::ASSESSED->value,
                'owner_id' => $owner->getKey(),
                'inherent_likelihood' => 4,
                'inherent_impact' => 5,
                'residual_likelihood' => 2,
                'residual_impact' => 3,
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'RISK-001')
            ->assertJsonPath('data.inherent_risk', 20)
            ->assertJsonPath('data.residual_risk', 6);

        $risk = Risk::query()->sole();
        $this->assertSame(20.0, (float) $risk->inherent_risk);
        $this->assertSame(6.0, (float) $risk->residual_risk);

        $this->withToken($this->token())
            ->getJson('/api/risks?search=Backup&sort=residual_risk&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'RISK-001');
    }

    #[Test]
    public function assets_and_vendors_use_their_actual_columns_for_reads_and_writes(): void
    {
        $owner = User::factory()->create();

        Asset::factory()->create([
            'name' => 'Switch A',
            'asset_tag' => 'ASSET-A',
            'hostname' => 'switch-a',
        ]);

        $this->withToken($this->token())
            ->getJson('/api/assets?search=switch-a&sort=name&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Switch A');

        $this->withToken($this->token())
            ->postJson('/api/assets', [
                'name' => 'Firewall A',
                'asset_tag' => 'ASSET-B',
                'hostname' => 'firewall-a',
                'ip_address' => '172.16.16.16',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Firewall A');

        Vendor::factory()->create([
            'name' => 'Example Vendor',
            'risk_rating' => VendorRiskRating::MEDIUM->value,
        ]);

        $this->withToken($this->token())
            ->getJson('/api/vendors?search=Example&sort=risk_rating&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Example Vendor');

        $this->withToken($this->token())
            ->postJson('/api/vendors', [
                'name' => 'Second Vendor',
                'url' => 'https://vendor.example.test',
                'vendor_manager_id' => $owner->getKey(),
                'status' => VendorStatus::PENDING->value,
                'risk_rating' => VendorRiskRating::HIGH->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Second Vendor');
    }

    #[Test]
    public function applications_use_owner_type_status_and_required_relations(): void
    {
        $owner = User::factory()->create();
        $vendor = Vendor::factory()->create();

        $this->withToken($this->token())
            ->postJson('/api/applications', [
                'name' => 'Discovery Console',
                'owner_id' => $owner->getKey(),
                'vendor_id' => $vendor->getKey(),
                'type' => ApplicationType::SERVER->value,
                'status' => ApplicationStatus::DISCOVERED->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.owner_id', $owner->getKey())
            ->assertJsonPath('data.vendor_id', $vendor->getKey());

        $application = Application::query()->sole();
        $this->assertNotNull($application);
        $this->assertSame($owner->getKey(), $application->owner_id);
    }

    #[Test]
    public function a_viewer_cannot_write_through_the_api(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);

        $token = $viewer->createToken('read-only')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/standards', [
                'code' => 'NOPE',
                'name' => 'No Permission',
                'authority' => 'Nobody',
            ])
            ->assertForbidden();
    }

    private function token(): string
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        return $admin->createToken('api-test')->plainTextToken;
    }
}
