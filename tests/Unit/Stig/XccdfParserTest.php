<?php

namespace Tests\Unit\Stig;

use App\Services\Stig\XccdfParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class XccdfParserTest extends TestCase
{
    #[Test]
    public function it_parses_the_benchmark_every_target_and_rule_facts(): void
    {
        $parsed = app(XccdfParser::class)->parse($this->xml());

        $this->assertSame(
            'Microsoft Windows Server 2022 Security Technical Implementation Guide',
            $parsed['benchmark']['title']
        );
        $this->assertSame('2', $parsed['benchmark']['version']);
        $this->assertSame(4, $parsed['benchmark']['rules']);
        $this->assertCount(2, $parsed['targets']);
        $this->assertSame('ws2022-scan-01', $parsed['targets'][0]['target']);
        $this->assertSame('2026-12-02T08:10:00+00:00', $parsed['targets'][0]['captured_at']?->toIso8601String());
        $this->assertSame(4, $parsed['targets'][0]['scanned']);
    }

    #[Test]
    public function it_maps_results_to_check_statuses_and_never_treats_not_checked_as_a_pass(): void
    {
        $checks = $this->checksByVuln(app(XccdfParser::class)->parse($this->xml())['targets'][0]['checks']);

        $this->assertSame('not_a_finding', $checks['V-000001']['status']);
        $this->assertSame('open', $checks['V-000002']['status']);
        $this->assertSame('not_applicable', $checks['V-000003']['status']);
        $this->assertSame('not_reviewed', $checks['V-000004']['status']);
    }

    #[Test]
    public function it_takes_severity_and_cci_references_from_the_benchmark_rule_definitions(): void
    {
        $checks = $this->checksByVuln(app(XccdfParser::class)->parse($this->xml())['targets'][0]['checks']);

        $this->assertSame('high', $checks['V-000001']['severity']);
        $this->assertSame(['CCI-001082'], $checks['V-000001']['ccis']);
        $this->assertSame('medium', $checks['V-000002']['severity']);
        $this->assertSame(['CCI-001310'], $checks['V-000002']['ccis']);
        $this->assertNull($checks['V-000001']['severity_override']);
    }

    #[Test]
    public function it_keeps_targets_separate(): void
    {
        $parsed = app(XccdfParser::class)->parse($this->xml());

        $second = $this->checksByVuln($parsed['targets'][1]['checks']);

        $this->assertSame('ws2022-scan-02', $parsed['targets'][1]['target']);
        $this->assertSame('not_a_finding', $second['V-000002']['status']);
    }

    #[Test]
    public function it_rejects_a_document_type_declaration(): void
    {
        $xml = str_replace(
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<?xml version="1.0"?><!DOCTYPE Benchmark [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>',
            $this->xml()
        );

        $this->expectException(InvalidArgumentException::class);

        app(XccdfParser::class)->parse($xml);
    }

    #[Test]
    public function it_rejects_a_bare_test_result_with_a_clear_message(): void
    {
        $xml = '<TestResult xmlns="http://checklists.nist.gov/xccdf/1.2"><target>host</target></TestResult>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bare TestResult');

        app(XccdfParser::class)->parse($xml);
    }

    #[Test]
    public function it_rejects_a_file_that_is_not_a_benchmark(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(XccdfParser::class)->parse('<BENCHMARK><title>x</title></BENCHMARK>');
    }

    /**
     * @param  list<array<string, mixed>>  $checks
     * @return array<string, array<string, mixed>>
     */
    private function checksByVuln(array $checks): array
    {
        $byVuln = [];

        foreach ($checks as $check) {
            $byVuln[$check['vuln_id']] = $check;
        }

        return $byVuln;
    }

    private function xml(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/stig/ws2022-scan.xml'));
    }
}
