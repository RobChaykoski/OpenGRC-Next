<?php

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WstgFrameworkImportTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_imports_the_owasp_wstg_v42_catalogue_idempotently(): void
    {
        $this->artisan('opengrc:framework-import', ['code' => 'OWASP-WSTG-v42'])
            ->assertSuccessful();

        $standard = DB::table('standards')->where('code', 'OWASP-WSTG-v42')->first();

        $this->assertNotNull($standard);
        $this->assertSame('OWASP Foundation', $standard->authority);
        $this->assertSame('https://wstg.owasp.org/v4.2/', $standard->reference_url);
        $this->assertSame(97, DB::table('controls')->where('standard_id', $standard->id)->count());
        $this->assertSame(97, DB::table('controls')->where('standard_id', $standard->id)->distinct()->count('code'));

        $first = DB::table('controls')
            ->where('standard_id', $standard->id)
            ->where('code', 'WSTG-INFO-01')
            ->first();

        $this->assertNotNull($first);
        $this->assertSame('Conduct Search Engine Discovery and Reconnaissance for Information Leakage', $first->title);
        $this->assertStringContainsString('search engines', $first->description);
        $this->assertStringContainsString('Test Objectives', $first->discussion);
        $this->assertStringContainsString('How to Test', $first->discussion);
        $this->assertStringNotContainsString('](', $first->discussion);

        $last = DB::table('controls')
            ->where('standard_id', $standard->id)
            ->where('code', 'WSTG-APIT-01')
            ->first();

        $this->assertNotNull($last);
        $this->assertSame('Testing GraphQL', $last->title);

        $merged = DB::table('controls')
            ->where('standard_id', $standard->id)
            ->where('code', 'WSTG-INPV-03')
            ->first();

        $this->assertNotNull($merged);
        $this->assertSame('Testing for HTTP Verb Tampering', $merged->title);
        $this->assertStringContainsString('This content has been merged into: Test HTTP Methods', $merged->description);

        $this->artisan('opengrc:framework-import', ['code' => 'OWASP-WSTG-v42'])
            ->assertSuccessful();

        $this->assertSame(97, DB::table('controls')->where('standard_id', $standard->id)->count());
    }

    #[Test]
    public function the_catalogue_entry_records_wstg_provenance_and_licence(): void
    {
        $definition = config('framework_catalog.standards')['OWASP-WSTG-v42'];

        $this->assertSame('OWASP Foundation', $definition['authority']);
        $this->assertSame('CC BY-SA 4.0', $definition['licence']);
        $this->assertSame('conditional', $definition['redistributable']);
        $this->assertSame('https://github.com/OWASP/wstg/tree/v4.2', $definition['provenance']);
        $this->assertSame(97, $definition['expected_controls']);
        $this->assertFileExists(base_path('resources/data/OWASP-WSTG-v42-NOTICE.txt'));
        $this->assertFileExists(base_path('resources/data/OWASP-WSTG-v42-LICENSE.txt'));
    }
}
