<?php

namespace Tests\Unit\Patch;

use App\Services\Patch\NessusParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NessusParserTest extends TestCase
{
    #[Test]
    public function it_parses_the_report_hosts_and_severity_counts(): void
    {
        $parsed = app(NessusParser::class)->parse($this->xml());
        [$first, $second] = $parsed['hosts'];

        $this->assertSame('Weekly patch scan', $parsed['report']);
        $this->assertSame('win-01', $first['hostname']);
        $this->assertSame('10.0.0.51', $first['ip']);
        $this->assertSame('win-01.corp.example', $first['fqdn']);
        $this->assertSame('Microsoft Windows Server 2022', $first['os']);
        $this->assertSame('2026-12-03T08:12:00+00:00', $first['captured_at']?->toIso8601String());
        $this->assertSame(5, $first['items']);
        $this->assertSame(
            ['info' => 1, 'low' => 1, 'medium' => 1, 'high' => 1, 'critical' => 1],
            $first['counts']
        );
        $this->assertSame(['100001'], $first['plugins']['critical']);
        $this->assertSame(['100002'], $first['plugins']['high']);
        $this->assertSame(['100003'], $first['plugins']['medium']);

        // The second host has two medium items and no high item.
        $this->assertSame(0, $second['counts']['high']);
        $this->assertSame(2, $second['counts']['medium']);
    }

    #[Test]
    public function it_rejects_a_file_that_is_not_a_nessus_export(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(NessusParser::class)->parse('<REPORT><host/></REPORT>');
    }

    #[Test]
    public function it_rejects_a_document_type_declaration(): void
    {
        $xml = str_replace(
            '<?xml version="1.0" ?>',
            '<?xml version="1.0"?><!DOCTYPE NessusClientData_v2 [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>',
            $this->xml()
        );

        $this->expectException(InvalidArgumentException::class);

        app(NessusParser::class)->parse($xml);
    }

    private function xml(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/nessus/patch-scan.nessus'));
    }
}
