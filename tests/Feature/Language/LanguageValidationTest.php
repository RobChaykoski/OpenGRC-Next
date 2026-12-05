<?php

namespace Tests\Feature\Language;

use App\Enums\EffortLevel;
use App\Enums\ImpactLevel;
use App\Enums\LanguageLayerKey;
use App\Enums\PracticeStatus;
use App\Models\LanguageContent;
use App\Models\LanguageLayer;
use App\Models\Practice;
use App\Services\Language\LanguageValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LanguageValidationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_complete_practice_passes_with_a_high_score(): void
    {
        $practice = $this->completePractice();

        $report = app(LanguageValidator::class)->validate($practice);

        $this->assertTrue($report->passed());
        $this->assertGreaterThanOrEqual(80, $report->score);
        $this->assertContains($report->band, ['Silver', 'Gold']);
    }

    #[Test]
    public function a_framework_reference_in_a_business_title_fails(): void
    {
        $practice = $this->completePractice();
        $practice->languageContent(LanguageLayerKey::Business)?->update(['title' => 'SOC 2 access control']);

        $report = app(LanguageValidator::class)->validate($practice->fresh());

        $this->assertArrayHasKey('business.title', $report->errors);
        $this->assertFalse($report->passed());
    }

    #[Test]
    public function a_missing_required_layer_fails(): void
    {
        $practice = $this->completePractice();
        $practice->languageContent(LanguageLayerKey::Business)?->delete();

        $report = app(LanguageValidator::class)->validate($practice->fresh());

        $this->assertArrayHasKey('business', $report->errors);
        $this->assertFalse($report->passed());
    }

    #[Test]
    public function compliance_jargon_in_a_business_title_fails(): void
    {
        $practice = $this->completePractice();
        $practice->languageContent(LanguageLayerKey::Business)?->update(['title' => 'Control effectiveness review']);

        $report = app(LanguageValidator::class)->validate($practice->fresh());

        $this->assertArrayHasKey('business.title', $report->errors);
        $this->assertFalse($report->passed());
    }

    #[Test]
    public function a_reading_level_above_grade_twelve_fails(): void
    {
        $practice = $this->completePractice();
        $practice->languageContent(LanguageLayerKey::Business)?->update([
            'description' => 'Authentication mechanisms shall be employed to ensure that adequate identification and verification processes are consistently maintained across all organizational information systems and supporting infrastructure.',
        ]);

        $report = app(LanguageValidator::class)->validate($practice->fresh());

        $this->assertArrayHasKey('readability', $report->errors);
        $this->assertGreaterThan(12, $report->grade);
    }

    #[Test]
    public function a_generic_proof_is_a_warning_not_a_publication_block(): void
    {
        $practice = $this->completePractice();
        $operational = $practice->languageContent(LanguageLayerKey::Operational);
        $content = $operational?->content ?? [];
        $content['proof_examples'] = ['Evidence'];
        $operational?->update(['content' => $content]);

        $report = app(LanguageValidator::class)->validate($practice->fresh());

        $this->assertArrayHasKey('operational.proof_examples', $report->warnings);
        $this->assertTrue($report->passed());
    }

    #[Test]
    public function the_compliance_layer_may_contain_framework_references(): void
    {
        $practice = $this->completePractice();
        $practice->languageContent(LanguageLayerKey::Compliance)?->update([
            'title' => 'SOC 2 CC6.3 access control',
        ]);

        $report = app(LanguageValidator::class)->validate($practice->fresh());

        $this->assertArrayNotHasKey('compliance.title', $report->errors);
        $this->assertTrue($report->passed());
    }

    private function completePractice(): Practice
    {
        $practice = Practice::query()->create([
            'code' => 'PRAC-T-'.Str::upper(Str::random(6)),
            'slug' => 'practice-'.Str::lower(Str::random(8)),
            'name' => 'Protect employee accounts',
            'category' => 'protect-accounts',
            'status' => PracticeStatus::Draft,
            'effort' => EffortLevel::Low,
            'impact' => ImpactLevel::High,
        ]);

        $this->addLayer($practice, LanguageLayerKey::Business, 'Protect employee accounts', 'Prevent someone from using a stolen password to reach company systems.', [
            'risk' => 'An attacker could sign in as an employee and read email or customer records.',
            'impact' => 'Customer information and daily operations could be exposed.',
        ]);

        $this->addLayer($practice, LanguageLayerKey::Operational, 'Require a second sign-in step', 'Give every employee a second check when they sign in.', [
            'actions' => [
                'Enable Multi-Factor Authentication (MFA) for all employee accounts.',
                'Review administrator accounts every quarter.',
            ],
            'proof_examples' => [
                'Microsoft Entra MFA report.',
                'Conditional Access policy export.',
            ],
            'estimated_effort' => '30-60 minutes',
            'estimated_time' => '30-60 minutes',
        ]);

        $this->addLayer($practice, LanguageLayerKey::Technical, 'Identity provider configuration', 'The technical settings behind the practice.', [
            'technologies' => ['Microsoft Entra ID', 'Conditional Access'],
            'configuration_requirements' => ['MFA required for all users'],
        ]);

        $this->addLayer($practice, LanguageLayerKey::Compliance, 'Access control requirements', 'Where this practice supports a framework requirement.', [
            'controls' => ['SOC 2 CC6.3', 'ISO 27001 A.5.17'],
        ]);

        return $practice;
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function addLayer(Practice $practice, LanguageLayerKey $layer, string $title, string $description, array $content): LanguageContent
    {
        return $practice->languageContents()->create([
            'language_layer_id' => LanguageLayer::idFor($layer),
            'locale' => 'en',
            'title' => $title,
            'description' => $description,
            'content' => $content,
        ]);
    }
}
