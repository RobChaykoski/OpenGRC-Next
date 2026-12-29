<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\DataExposure;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\SqlCompliance;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\DataAsset;
use App\Models\DataCatalogReview;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SqlComplianceTest extends TestCase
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
    public function a_viewer_sees_catalog_suggestions_without_database_management_or_secrets(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $source = $this->source();
        $this->databaseEvidence($source, 'shop-pg', 'shop');

        $this->actingAs($viewer)
            ->get(SqlCompliance::getUrl())
            ->assertOk()
            ->assertSee(__('sql_compliance.title'))
            ->assertSee('shop')
            ->assertSee('shop-pg')
            ->assertSee('Personal Information')
            ->assertSee(__('sql_compliance.suggestions.tag_rationale', ['tag' => 'PII.Sensitive', 'count' => 3]))
            ->assertSee(__('sql_compliance.callout.title'))
            ->assertDontSee('super-secret-catalog-token')
            ->assertDontSee(__('sql_compliance.actions.accept'))
            ->assertDontSee(__('sql_compliance.actions.collect_catalog'))
            ->assertDontSee(__('sql_compliance.actions.select_all_pending'));
    }

    #[Test]
    public function an_unclassified_database_gets_a_review_prompt_not_a_guessed_classification(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $source = $this->source();
        $this->databaseEvidence($source, 'ops-pg', 'ops', tags: [], mapped: [], classified: 0);

        $this->actingAs($viewer)
            ->get(SqlCompliance::getUrl())
            ->assertOk()
            ->assertSee(__('sql_compliance.suggestions.unclassified'))
            ->assertSee(__('sql_compliance.suggestion.not_suggested'))
            ->assertDontSee('Personal Information');
    }

    #[Test]
    public function a_viewer_cannot_accept_a_catalog_suggestion(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $source = $this->source();
        $key = $this->databaseEvidence($source, 'shop-pg', 'shop');

        Livewire::actingAs($viewer)
            ->test(SqlCompliance::class)
            ->call('accept', $key)
            ->assertForbidden();

        $this->assertDatabaseCount('data_assets', 0);
        $this->assertDatabaseCount('data_catalog_reviews', 0);
    }

    #[Test]
    public function an_editor_accepts_a_suggestion_into_the_data_asset_register_idempotently(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $source = $this->source();
        $key = $this->databaseEvidence($source, 'shop-pg', 'shop');

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('accept', $key)
            ->assertNotified(__('sql_compliance.notifications.accepted'));

        $asset = DataAsset::query()->sole();
        $review = DataCatalogReview::query()->sole();

        $this->assertStringStartsWith('SQL-', $asset->code);
        $this->assertSame('shop · shop-pg', $asset->name);
        $this->assertSame('personal_information', $asset->classification?->code);
        $this->assertSame(4, $asset->sensitivity);
        $this->assertSame(['pii'], $asset->data_types);
        $this->assertSame(DataExposure::UNKNOWN, $asset->exposure);
        $this->assertNull($asset->business_criticality);
        $this->assertNull($asset->regulatory_regimes);
        $this->assertNull($asset->record_count);
        $this->assertSame($editor->getKey(), $asset->created_by);
        $this->assertNotNull($asset->last_reviewed_at);

        $this->assertSame('accepted', $review->status);
        $this->assertSame($asset->getKey(), $review->data_asset_id);
        $this->assertSame($editor->getKey(), $review->reviewer_id);
        $this->assertSame('personal_information', $review->suggestion['classification_code'] ?? null);

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('accept', $key)
            ->assertNotified(__('sql_compliance.notifications.already_accepted'));

        $this->assertDatabaseCount('data_assets', 1);
        $this->assertDatabaseCount('data_catalog_reviews', 1);
    }

    #[Test]
    public function an_editor_can_accept_selected_databases_and_dismiss_others(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $source = $this->source();
        $first = $this->databaseEvidence($source, 'shop-pg', 'shop');
        $second = $this->databaseEvidence($source, 'crm-pg', 'crm', tables: 6, columns: 30, owned: 4, classified: 2);
        $third = $this->databaseEvidence($source, 'docs-pg', 'docs', tables: 2, columns: 5, owned: 2, classified: 0, tags: [], mapped: []);

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('selectAllPending')
            ->set('selected', [$first, $second])
            ->call('acceptSelected')
            ->assertNotified(__('sql_compliance.notifications.selected_accepted', ['count' => 2]));

        $this->assertDatabaseCount('data_assets', 2);
        $this->assertDatabaseHas('data_catalog_reviews', [
            'external_key' => $first,
            'status' => 'accepted',
        ]);

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('dismiss', $third)
            ->assertNotified(__('sql_compliance.notifications.dismissed'));

        $this->assertDatabaseCount('data_assets', 2);
        $this->assertDatabaseHas('data_catalog_reviews', [
            'external_key' => $third,
            'status' => 'dismissed',
            'data_asset_id' => null,
        ]);
    }

    #[Test]
    public function an_exact_catalog_owner_is_suggested_and_assigned_on_acceptance(): void
    {
        $catalogOwner = User::factory()->create([
            'name' => 'Rob Chaykoski',
            'email' => 'rob@swocts.com',
            'role' => UserRole::Editor,
        ]);
        $reviewer = User::factory()->create(['role' => UserRole::Editor]);
        $source = $this->source();
        $key = $this->databaseEvidence($source, 'shop-pg', 'shop', owners: ['Rob Chaykoski']);

        $this->actingAs($reviewer)
            ->get(SqlCompliance::getUrl())
            ->assertOk()
            ->assertSee(__('sql_compliance.table.catalog_owner', ['owners' => 'Rob Chaykoski']))
            ->assertSee(__('sql_compliance.table.suggested_owner', ['owner' => 'Rob Chaykoski']));

        Livewire::actingAs($reviewer)
            ->test(SqlCompliance::class)
            ->call('accept', $key);

        $this->assertSame($catalogOwner->getKey(), DataAsset::query()->sole()->owner_id);
    }

    #[Test]
    public function an_openmetadata_owner_name_identifier_matches_an_email_based_opengrc_user(): void
    {
        $catalogOwner = User::factory()->create([
            'name' => 'rob@swocts.com',
            'email' => 'rob@swocts.com',
            'role' => UserRole::Editor,
        ]);
        $reviewer = User::factory()->create(['role' => UserRole::Editor]);
        $source = $this->source();
        $key = $this->databaseEvidence(
            $source,
            'shop-pg',
            'shop',
            owners: ['Rob Chaykoski'],
            ownerKeys: ['Rob Chaykoski', 'rob', 'rob@swocts.com'],
        );

        $this->actingAs($reviewer)
            ->get(SqlCompliance::getUrl())
            ->assertOk()
            ->assertSee(__('sql_compliance.table.suggested_owner', ['owner' => 'rob@swocts.com']));

        Livewire::actingAs($reviewer)
            ->test(SqlCompliance::class)
            ->call('accept', $key);

        $this->assertSame($catalogOwner->getKey(), DataAsset::query()->sole()->owner_id);
    }

    #[Test]
    public function a_viewer_can_export_the_review_as_csv(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $source = $this->source();
        $this->databaseEvidence($source, 'shop-pg', 'shop');

        Livewire::actingAs($viewer)
            ->test(SqlCompliance::class)
            ->call('exportReviews')
            ->assertFileDownloaded('sql-compliance-'.now()->format('Y-m-d').'.csv');
    }

    #[Test]
    public function pending_sql_reviews_appear_in_the_command_centre_and_action_queue(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $source = $this->source();
        $this->databaseEvidence($source, 'shop-pg', 'shop');

        $this->actingAs($editor)
            ->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(__('command_centre.catalog.sql_heading'))
            ->assertSee(__('command_centre.catalog.sql_detail', [
                'databases' => 1,
                'pending' => 1,
                'accepted' => 0,
                'sensitive' => 4,
                'tables' => 10,
            ]))
            ->assertSee(__('command_centre.queue.sql_review_pending', ['count' => 1]));
    }

    #[Test]
    public function a_tampered_or_stale_database_key_is_rejected_server_side(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $this->source();
        $this->databaseEvidence($this->source(), 'shop-pg', 'shop');

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('accept', 'openmetadata:database:fake.unknown')
            ->assertNotified(__('sql_compliance.errors.not_found'));

        $this->assertDatabaseCount('data_assets', 0);
        $this->assertDatabaseCount('data_catalog_reviews', 0);
    }

    #[Test]
    public function catalog_collection_requires_admin_mfa_and_denials_are_audited(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $adminWithoutMfa = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('collectCatalog')
            ->assertNotified(__('command_centre.action_notifications.denied_title'));

        Livewire::actingAs($adminWithoutMfa)
            ->test(SqlCompliance::class)
            ->call('collectCatalog')
            ->assertNotified(__('command_centre.action_notifications.denied_title'));

        $this->assertDatabaseHas('command_centre_actions', [
            'user_id' => $editor->getKey(),
            'action' => 'run_collection',
            'outcome' => 'denied',
        ]);
        $this->assertDatabaseHas('command_centre_actions', [
            'user_id' => $adminWithoutMfa->getKey(),
            'action' => 'run_collection',
            'outcome' => 'denied',
            'detail' => __('command_centre.reasons.mfa_required'),
        ]);
        $this->assertDatabaseCount('evidence_jobs', 0);
    }

    #[Test]
    public function an_admin_with_mfa_can_run_catalog_collection_from_the_sql_compliance_page(): void
    {
        Cache::flush();
        Http::fake([
            'https://catalog.example.test/api/v1/tables*' => Http::response([
                'data' => [],
                'paging' => ['total' => 0],
            ]),
        ]);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->enrolMfa($admin);
        $source = $this->source();

        Livewire::actingAs($admin)
            ->test(SqlCompliance::class)
            ->assertSee(__('sql_compliance.actions.collect_catalog'))
            ->call('collectCatalog')
            ->assertNotified(__('sql_compliance.notifications.collected'));

        $this->assertDatabaseHas('command_centre_actions', [
            'user_id' => $admin->getKey(),
            'action' => 'run_collection',
            'outcome' => 'succeeded',
        ]);
        $this->assertDatabaseCount('evidence_jobs', 1);
        $this->assertDatabaseHas('evidence_records', [
            'source_id' => $source->getKey(),
            'external_id' => 'openmetadata:catalog',
            'evidence_type' => 'catalog-governance',
        ]);
    }

    #[Test]
    public function an_editor_cannot_dismiss_an_already_accepted_database(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $source = $this->source();
        $key = $this->databaseEvidence($source, 'shop-pg', 'shop');

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('accept', $key);

        Livewire::actingAs($editor)
            ->test(SqlCompliance::class)
            ->call('dismiss', $key)
            ->assertNotified(__('sql_compliance.errors.already_accepted'));

        $this->assertDatabaseHas('data_catalog_reviews', [
            'external_key' => $key,
            'status' => 'accepted',
        ]);
    }

    private function source(): EvidenceSource
    {
        return EvidenceSource::query()->firstOrCreate(
            ['name' => 'OpenMetadata (production)'],
            [
                'type' => EvidenceSourceType::OpenMetadata,
                'enabled' => true,
                'configuration' => [
                    'base_url' => 'https://catalog.example.test/api',
                    'token' => 'super-secret-catalog-token',
                ],
            ],
        );
    }

    /**
     * @param  array<string, int>  $tags
     * @param  array<string, int>  $mapped
     */
    private function databaseEvidence(
        EvidenceSource $source,
        string $service,
        string $database,
        int $tables = 10,
        int $columns = 60,
        int $owned = 8,
        int $classified = 4,
        array $tags = ['PII.Sensitive' => 3],
        array $mapped = ['personal_information' => 3],
        array $owners = [],
        array $ownerKeys = [],
    ): string {
        $key = 'openmetadata:database:'.$service.'.'.$database;
        $payload = [
            'source' => 'openmetadata',
            'service' => ['name' => $service],
            'database' => ['name' => $database],
            'schemaCount' => 2,
            'tableCount' => $tables,
            'columnCount' => $columns,
            'ownedTableCount' => $owned,
            'classifiedTableCount' => $classified,
            'sensitiveTableCount' => $tags === [] ? 0 : $classified,
            'unownedTableCount' => $tables - $owned,
            'unclassifiedTableCount' => $tables - $classified,
            'ownerCoveragePercent' => $tables > 0 ? round($owned / $tables * 100, 1) : 0.0,
            'classificationCoveragePercent' => $tables > 0 ? round($classified / $tables * 100, 1) : 0.0,
            'classificationNamespaces' => ['pii'],
            'classificationTags' => $tags,
            'mappedClassifications' => $mapped,
            'owners' => $owners,
            'ownerKeys' => $ownerKeys,
            'paginationComplete' => true,
            'capturedAt' => now()->toIso8601ZuluString(),
        ];

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => $key,
            'evidence_type' => 'catalog-database',
            'status' => ControlStatus::Failed,
            'collected_at' => now(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);

        return $key;
    }

    private function enrolMfa(User $user): void
    {
        $user->breezySessions()->create([
            'two_factor_secret' => 'test-secret',
            'two_factor_recovery_codes' => [],
            'two_factor_confirmed_at' => now(),
            'panel_id' => 'app',
        ]);

        $user->load('breezySession');
        $user->unsetRelation('breezySession');
    }
}
