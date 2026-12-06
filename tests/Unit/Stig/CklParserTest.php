<?php

namespace Tests\Unit\Stig;

use App\Services\Stig\CklParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CklParserTest extends TestCase
{
    #[Test]
    public function it_parses_the_benchmark_the_asset_and_one_row_per_check(): void
    {
        $parsed = app(CklParser::class)->parse($this->xml());

        $this->assertSame(
            'Windows Server 2022 Security Technical Implementation Guide',
            $parsed['benchmark']['title']
        );
        $this->assertSame('2', $parsed['benchmark']['version']);
        $this->assertSame('1', $parsed['benchmark']['release']);
        $this->assertSame('ws2022-01', $parsed['asset']['hostname']);
        $this->assertSame('10.0.0.21', $parsed['asset']['ip']);
        $this->assertSame('UNCLASSIFIED', $parsed['asset']['marking']);
        $this->assertSame('2026-11-30T14:05:00+00:00', $parsed['captured_at']?->toIso8601String());
        $this->assertCount(6, $parsed['checks']);
    }

    #[Test]
    public function it_keeps_every_cci_reference_and_deduplicates_repeats(): void
    {
        $checks = $this->checksByRule(app(CklParser::class)->parse($this->xml()));

        $this->assertSame(['CCI-001082', 'CCI-000052'], $checks['SV-000001r1_rule']['ccis']);
        $this->assertSame(['CCI-000206'], $checks['SV-000005r1_rule']['ccis']);
    }

    #[Test]
    public function it_normalises_status_spellings_and_never_treats_an_unknown_as_a_pass(): void
    {
        $parsed = app(CklParser::class)->parse($this->xml());
        $checks = $this->checksByRule($parsed);

        $this->assertSame('not_a_finding', $checks['SV-000001r1_rule']['status']);
        $this->assertSame('open', $checks['SV-000002r1_rule']['status']);
        $this->assertSame('not_applicable', $checks['SV-000003r1_rule']['status']);
        $this->assertSame('not_reviewed', $checks['SV-000004r1_rule']['status']);
        // "Not a Finding" with spaces is still a pass.
        $this->assertSame('not_a_finding', $checks['SV-000005r1_rule']['status']);
        // An empty status is unknown, not reviewed.
        $this->assertSame('unknown', $checks['SV-000006r1_rule']['status']);
        $this->assertSame(1, $parsed['unparsed_statuses']);
    }

    #[Test]
    public function it_maps_cat_roman_severities_and_keeps_an_override_as_a_fact(): void
    {
        $checks = $this->checksByRule(app(CklParser::class)->parse($this->xml()));

        $this->assertSame('medium', $checks['SV-000005r1_rule']['severity']);
        $this->assertSame('medium', $checks['SV-000002r1_rule']['severity']);
        $this->assertSame('low', $checks['SV-000002r1_rule']['severity_override']);
        $this->assertSame('A compensating control covers this path.', $checks['SV-000002r1_rule']['severity_justification']);
        // An override never changes the status.
        $this->assertSame('open', $checks['SV-000002r1_rule']['status']);
    }

    #[Test]
    public function it_does_not_return_rule_text_finding_details_or_comments(): void
    {
        $check = $this->checksByRule(app(CklParser::class)->parse($this->xml()))['SV-000001r1_rule'];

        $this->assertArrayNotHasKey('rule_title', $check);
        $this->assertArrayNotHasKey('finding_details', $check);
        $this->assertArrayNotHasKey('comments', $check);
    }

    #[Test]
    public function it_reads_every_istig_in_a_combined_checklist(): void
    {
        $parsed = app(CklParser::class)->parse(
            (string) file_get_contents(base_path('tests/Fixtures/stig/ws2022-combined.ckl'))
        );

        $this->assertSame(
            'Windows Server 2022 Security Technical Implementation Guide',
            $parsed['benchmark']['title']
        );
        $this->assertCount(4, $parsed['checks']);
        $this->assertSame(
            ['not_a_finding', 'open', 'not_applicable', 'not_reviewed'],
            array_column($parsed['checks'], 'status')
        );
    }

    #[Test]
    public function it_rejects_a_document_type_declaration(): void
    {
        $xml = str_replace(
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<?xml version="1.0"?><!DOCTYPE CHECKLIST [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>',
            $this->xml()
        );

        $this->expectException(InvalidArgumentException::class);

        app(CklParser::class)->parse($xml);
    }

    #[Test]
    public function it_rejects_a_file_that_is_not_a_checklist(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(CklParser::class)->parse('<BENCHMARK><title>x</title></BENCHMARK>');
    }

    #[Test]
    public function it_rejects_a_checklist_with_no_benchmark_title(): void
    {
        $xml = str_replace(
            '<SI_DATA><SID_NAME>title</SID_NAME><SID_DATA>Windows Server 2022 Security Technical Implementation Guide</SID_DATA></SI_DATA>',
            '',
            $this->xml()
        );

        $this->expectException(InvalidArgumentException::class);

        app(CklParser::class)->parse($xml);
    }

    #[Test]
    public function it_rejects_a_checklist_with_no_host(): void
    {
        $xml = str_replace(
            ['<HOST_NAME>ws2022-01</HOST_NAME>', '<HOST_FQDN>ws2022-01.corp.example</HOST_FQDN>'],
            ['', ''],
            $this->xml()
        );

        $this->expectException(InvalidArgumentException::class);

        app(CklParser::class)->parse($xml);
    }

    #[Test]
    public function it_refuses_a_file_over_the_configured_limit(): void
    {
        config(['stig.max_bytes' => 100]);

        $this->expectException(InvalidArgumentException::class);

        app(CklParser::class)->parse($this->xml());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function checksByRule(array $parsed): array
    {
        $byRule = [];

        foreach ($parsed['checks'] as $check) {
            $byRule[$check['rule_id']] = $check;
        }

        return $byRule;
    }

    private function xml(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/stig/ws2022-mini.ckl'));
    }
}
