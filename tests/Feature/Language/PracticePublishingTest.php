<?php

namespace Tests\Feature\Language;

use App\Enums\ControlStatus;
use App\Enums\EvidenceSourceType;
use App\Models\Control;
use App\Models\EvidenceRecord;
use App\Models\EvidenceSource;
use App\Models\Practice;
use App\Services\Language\LanguageValidator;
use App\Services\Language\PracticeDependencyService;
use App\Services\Language\PracticePublisher;
use Database\Seeders\PracticeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PracticePublishingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_seeded_catalogue_passes_the_gate(): void
    {
        $this->seed(PracticeSeeder::class);

        $this->assertSame(11, Practice::query()->count());

        $practice = Practice::query()->where('slug', 'protect-employee-accounts')->firstOrFail();
        $report = app(LanguageValidator::class)->validate($practice);

        $this->assertTrue($report->passed(), implode(' ', $report->errorMessages()));
    }

    #[Test]
    public function publishing_a_complete_practice_sets_the_publication_fields(): void
    {
        $this->seed(PracticeSeeder::class);
        $practice = Practice::query()->where('slug', 'protect-employee-accounts')->firstOrFail();

        $report = app(PracticePublisher::class)->publish($practice);

        $practice->refresh();

        $this->assertTrue($practice->isPublished());
        $this->assertNotNull($practice->published_at);
        $this->assertSame($report->score, $practice->language_score);
    }

    #[Test]
    public function publishing_without_language_layers_is_blocked(): void
    {
        $practice = Practice::query()->create([
            'code' => 'PRAC-X-1',
            'slug' => 'incomplete-practice',
            'name' => 'Incomplete practice',
            'category' => 'protect-accounts',
            'status' => 'draft',
        ]);

        $this->expectException(ValidationException::class);

        app(PracticePublisher::class)->publish($practice);
    }

    #[Test]
    public function unpublishing_returns_the_practice_to_draft(): void
    {
        $this->seed(PracticeSeeder::class);
        $practice = Practice::query()->where('slug', 'protect-employee-accounts')->firstOrFail();

        app(PracticePublisher::class)->publish($practice);
        app(PracticePublisher::class)->unpublish($practice);

        $practice->refresh();

        $this->assertFalse($practice->isPublished());
        $this->assertNull($practice->published_at);
    }

    #[Test]
    public function a_practice_with_controls_cannot_be_deleted(): void
    {
        $this->seed(PracticeSeeder::class);
        $practice = Practice::query()->where('slug', 'protect-employee-accounts')->firstOrFail();
        $control = Control::factory()->create();

        $practice->controls()->attach($control->getKey(), ['mapping_type' => 'full']);

        $this->expectException(LogicException::class);

        $practice->delete();
    }

    #[Test]
    public function one_evidence_record_can_support_many_practices(): void
    {
        $this->seed(PracticeSeeder::class);

        $accounts = Practice::query()->where('slug', 'protect-employee-accounts')->firstOrFail();
        $access = Practice::query()->where('slug', 'review-who-has-access')->firstOrFail();

        $source = EvidenceSource::query()->create([
            'name' => 'Test source',
            'type' => EvidenceSourceType::Wazuh,
            'enabled' => true,
            'configuration' => [],
        ]);

        $evidence = EvidenceRecord::query()->create([
            'source_id' => $source->getKey(),
            'external_id' => 'test-evidence',
            'evidence_type' => 'test',
            'status' => ControlStatus::Effective,
            'collected_at' => now(),
            'payload' => ['ok' => true],
            'payload_sha256' => hash('sha256', '{"ok":true}'),
            'idempotency_key' => (string) Str::uuid(),
            'ingested_at' => now(),
            'created_at' => now(),
        ]);

        $accounts->evidenceRecords()->attach($evidence->getKey());
        $access->evidenceRecords()->attach($evidence->getKey());

        $this->assertSame(1, $accounts->evidenceRecords()->count());
        $this->assertSame(1, $access->evidenceRecords()->count());
    }

    #[Test]
    public function a_dependency_cycle_is_rejected(): void
    {
        $this->seed(PracticeSeeder::class);

        $accounts = Practice::query()->where('slug', 'protect-employee-accounts')->firstOrFail();
        $access = Practice::query()->where('slug', 'review-who-has-access')->firstOrFail();
        $service = app(PracticeDependencyService::class);

        $service->link($accounts, $access);

        $this->expectException(\InvalidArgumentException::class);

        $service->link($access, $accounts);
    }
}
