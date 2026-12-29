<?php

namespace Tests\Feature;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Enums\UserRole;
use App\Filament\Pages\DataGovernanceReport;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\DataAsset;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class DataGovernanceReportTest extends TestCase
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
    public function a_viewer_can_open_the_report_and_it_contains_governance_snapshots(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $source = $this->source();
        $this->governanceEvidence($source);
        $this->databaseEvidence($source);
        DataAsset::factory()->create(['code' => 'OM-CUSTOMER-1234']);
        DataAsset::factory()->create(['code' => 'SQL-SHOP-1234', 'owner_id' => null, 'classification_id' => null]);

        $this->actingAs($viewer)
            ->get(DataGovernanceReport::getUrl())
            ->assertOk()
            ->assertSee(__('data_governance_report.title'))
            ->assertSee(__('data_governance_report.catalog.heading'))
            ->assertSee(__('data_governance_report.sql.heading'))
            ->assertSee(__('data_governance_report.assets.heading'))
            ->assertSee(__('data_governance_report.trends.heading'))
            ->assertSee('shop')
            ->assertSee('Non-sensitive')
            ->assertDontSee('super-secret-catalog-token')
            ->assertDontSee('customer_table');
    }

    #[Test]
    public function the_report_can_be_downloaded_as_a_pdf(): void
    {
        $source = $this->source();
        $this->governanceEvidence($source);
        $this->databaseEvidence($source);

        $response = (new DataGovernanceReport)->downloadPdf();

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();

        $this->assertStringStartsWith('%PDF', $content);
        $this->assertGreaterThan(1000, strlen($content));
    }

    private function source(): EvidenceSource
    {
        return EvidenceSource::create([
            'name' => 'OpenMetadata (production)',
            'type' => EvidenceSourceType::OpenMetadata,
            'enabled' => true,
            'configuration' => [
                'base_url' => 'https://catalog.example.test/api',
                'token' => 'super-secret-catalog-token',
            ],
        ]);
    }

    private function governanceEvidence(EvidenceSource $source): void
    {
        $payload = [
            'source' => 'openmetadata',
            'service' => ['name' => 'Analytics PostgreSQL', 'type' => 'postgres'],
            'tableCount' => 4,
            'columnCount' => 20,
            'ownedTableCount' => 4,
            'classifiedTableCount' => 4,
            'sensitiveTableCount' => 2,
            'classificationTags' => ['PII.Sensitive' => 2, 'PII.None' => 2],
            'mappedClassifications' => ['personal_information' => 2, 'non_sensitive' => 2],
        ];

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => 'openmetadata:catalog:Analytics PostgreSQL',
            'evidence_type' => 'catalog-governance',
            'status' => ControlStatus::Failed,
            'collected_at' => now(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);
    }

    private function databaseEvidence(EvidenceSource $source): void
    {
        $payload = [
            'source' => 'openmetadata',
            'service' => ['name' => 'Analytics PostgreSQL'],
            'database' => ['name' => 'shop'],
            'schemaCount' => 1,
            'tableCount' => 4,
            'columnCount' => 20,
            'ownedTableCount' => 4,
            'sensitiveTableCount' => 0,
            'classifiedTableCount' => 4,
            'classificationTags' => ['PII.None' => 4],
            'mappedClassifications' => ['non_sensitive' => 4],
            'owners' => ['Rob Chaykoski'],
            'ownerKeys' => ['Rob Chaykoski'],
            'paginationComplete' => true,
        ];

        EvidenceRecord::create([
            'source_id' => $source->getKey(),
            'external_id' => 'openmetadata:database:Analytics PostgreSQL.shop',
            'evidence_type' => 'catalog-database',
            'status' => ControlStatus::Failed,
            'collected_at' => now(),
            'payload' => $payload,
            'payload_sha256' => hash('sha256', json_encode($payload) ?: ''),
            'idempotency_key' => Str::uuid()->toString(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);
    }
}
