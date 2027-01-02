<?php

namespace Tests\Feature\Console;

use App\Services\ReferenceData\ReferenceDatasetRepository;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReferenceDatasetCommandTest extends TestCase
{
    #[Test]
    public function it_lists_registered_reference_datasets_without_importing_them(): void
    {
        $this->artisan('opengrc:reference-dataset --list')
            ->expectsOutputToContain('agent-index')
            ->expectsOutputToContain('CC BY 4.0')
            ->expectsOutputToContain('nothing is loaded into the OpenGRC database')
            ->assertSuccessful();
    }

    #[Test]
    public function it_validates_the_pinned_agent_index_snapshot(): void
    {
        $this->artisan('opengrc:reference-dataset agent-index --validate')
            ->expectsOutputToContain('PASS')
            ->expectsOutputToContain('check(s) passed for reference dataset [agent-index]')
            ->assertSuccessful();
    }

    #[Test]
    public function validation_fails_when_a_configured_hash_does_not_match(): void
    {
        config()->set(
            'reference_datasets.datasets.agent-index.sha256.agents',
            str_repeat('0', 64)
        );

        $this->artisan('opengrc:reference-dataset agent-index --validate')
            ->expectsOutputToContain('FAIL')
            ->expectsOutputToContain('check(s) failed for reference dataset [agent-index]')
            ->assertFailed();
    }

    #[Test]
    public function validation_fails_for_an_unknown_dataset(): void
    {
        $this->artisan('opengrc:reference-dataset does-not-exist --validate')
            ->expectsOutputToContain('Unknown reference dataset')
            ->assertFailed();
    }

    #[Test]
    public function it_returns_summary_counts_as_json(): void
    {
        $exitCode = Artisan::call('opengrc:reference-dataset', [
            'dataset' => 'agent-index',
            '--json' => true,
        ]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode);
        $this->assertSame('agent-index', $payload['code']);
        $this->assertSame(407, $payload['agents']['count']);
        $this->assertSame(503, $payload['auditors']['count']);
        $this->assertSame('CC BY 4.0', $payload['licence']);
        $this->assertSame('https://huggingface.co/datasets/theagentindex/agent-index-grc-ai-agents-and-auditors', $payload['provenance']);
        $this->assertSame('https://theagentindex.io/data/', $payload['source_url']);
        $this->assertStringContainsString('no records are loaded', strtolower((string) $payload['note']));
    }

    #[Test]
    public function it_filters_agents_by_category_framework_and_query(): void
    {
        $result = app(ReferenceDatasetRepository::class)->searchAgents('agent-index', [
            'category' => 'compliance',
            'framework' => 'soc2',
            'query' => 'continuous evidence',
        ]);

        $this->assertGreaterThan(0, $result['total']);
        $this->assertContains('vanta', array_column($result['records'], 'slug'));

        foreach ($result['records'] as $record) {
            $this->assertContains('compliance', $record['categories']);
            $this->assertContains('soc2', $record['frameworks']);
        }
    }

    #[Test]
    public function it_limits_agent_results_and_reports_the_total(): void
    {
        $this->artisan('opengrc:reference-dataset agent-index --type=agents --limit=2')
            ->expectsOutputToContain('Showing 2 of 407 matching agents record(s)')
            ->expectsOutputToContain('Reference data only; no database import')
            ->assertSuccessful();
    }

    #[Test]
    public function it_filters_auditors_by_framework_and_country_alias(): void
    {
        $this->artisan('opengrc:reference-dataset agent-index --type=auditors --framework="ISO 27001" --country=Canada --limit=5')
            ->expectsOutputToContain('Reference data only; no database import')
            ->assertSuccessful();

        $result = app(ReferenceDatasetRepository::class)->searchAuditors('agent-index', [
            'framework' => 'ISO 27001',
            'country' => 'CA',
        ]);

        $this->assertGreaterThan(0, $result['total']);
        foreach ($result['records'] as $record) {
            $this->assertContains('ISO 27001', $record['frameworks']);
            $this->assertSame('Canada', $record['hq_country']);
        }
    }

    #[Test]
    public function it_rejects_invalid_search_options(): void
    {
        $this->artisan('opengrc:reference-dataset agent-index --type=vendors')
            ->expectsOutputToContain('must be agents or auditors')
            ->assertFailed();

        $this->artisan('opengrc:reference-dataset agent-index --type=agents --limit=-1')
            ->expectsOutputToContain('non-negative integer')
            ->assertFailed();

        $this->artisan('opengrc:reference-dataset agent-index --type=auditors --category=compliance')
            ->expectsOutputToContain('apply only to agents')
            ->assertFailed();
    }

    #[Test]
    public function it_exports_search_results_as_json(): void
    {
        $exitCode = Artisan::call('opengrc:reference-dataset', [
            'dataset' => 'agent-index',
            '--type' => 'auditors',
            '--framework' => 'SOC 2',
            '--country' => 'US',
            '--limit' => 3,
            '--json' => true,
        ]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode);
        $this->assertSame('auditors', $payload['type']);
        $this->assertSame(3, $payload['returned']);
        $this->assertSame(3, count($payload['records']));
        $this->assertSame('US', $payload['filters']['country']);
    }
}
