<?php

namespace Tests\Feature;

use App\Enums\EvidenceSeverity;
use App\Enums\FindingSource;
use App\Enums\FindingStatus;
use App\Enums\UserRole;
use App\Filament\Pages\ExecutiveAssuranceReport;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Finding;
use App\Models\Risk;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class ExecutiveAssuranceReportTest extends TestCase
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
    public function a_viewer_can_open_the_executive_report(): void
    {
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        Risk::factory()->create(['name' => 'Third-party access risk', 'is_active' => true, 'residual_risk' => 20]);
        Finding::create([
            'title' => 'Open control gap',
            'description' => 'Condition and recommendation.',
            'severity' => EvidenceSeverity::High,
            'status' => FindingStatus::Open,
            'source' => FindingSource::Automated,
            'identified_at' => now(),
        ]);

        $this->actingAs($viewer)
            ->get(ExecutiveAssuranceReport::getUrl())
            ->assertOk()
            ->assertSee(__('executive_assurance.title'))
            ->assertSee(__('executive_assurance.sections.assurance'))
            ->assertSee(__('executive_assurance.sections.risks'))
            ->assertSee(__('executive_assurance.sections.zero_trust'))
            ->assertSee(__('executive_assurance.sections.governance'))
            ->assertSee(__('executive_assurance.sections.detection'))
            ->assertSee(__('detection.title'))
            ->assertSee(__('executive_assurance.sections.beyond_baseline'))
            ->assertSee(__('executive_assurance.beyond_baseline.empty'))
            ->assertSee('Third-party access risk')
            ->assertSee('Open control gap')
            ->assertSee(__('executive_assurance.actions.download_pdf'));
    }

    #[Test]
    public function the_executive_report_can_be_downloaded_as_a_pdf(): void
    {
        User::factory()->create(['role' => UserRole::Viewer]);
        Risk::factory()->create(['name' => 'Third-party access risk', 'is_active' => true, 'residual_risk' => 20]);

        $response = (new ExecutiveAssuranceReport)->downloadPdf();

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();

        $this->assertStringStartsWith('%PDF', $content);
        $this->assertGreaterThan(1000, strlen($content));
    }
}
