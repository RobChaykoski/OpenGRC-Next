<?php

namespace Tests\Feature\Network;

use App\Services\Network\FirmwareCatalogue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FirmwareCatalogueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('network_firmware', [
            'version' => 2,
            'updated_at' => '2026-12-01',
            'vendors' => [
                'opnsense' => [
                    'source' => 'https://example.test/opnsense',
                    'series' => [
                        '24.7' => [
                            'latest' => '24.7.11',
                            'supported' => true,
                            'eol' => null,
                            'checked_at' => '2026-12-04',
                        ],
                        '23.1' => [
                            'latest' => '23.1.11',
                            'supported' => false,
                            'eol' => '2024-07-31',
                            'checked_at' => '2026-12-04',
                        ],
                        '24.1' => [
                            'latest' => '24.1.10',
                            'supported' => true,
                            'eol' => '2025-01-01',
                        ],
                    ],
                ],
            ],
        ]);
    }

    #[Test]
    public function the_approved_version_is_current_and_supported(): void
    {
        $facts = app(FirmwareCatalogue::class)->facts('opnsense', '24.7.11');

        $this->assertTrue($facts['current']);
        $this->assertFalse($facts['endOfSupport']);
        $this->assertSame('24.7.11', $facts['latestVersion']);
        $this->assertSame(2, $facts['catalogue']['version']);
        $this->assertSame('2026-12-01', $facts['catalogue']['updatedAt']);
        $this->assertSame('2026-12-04', $facts['catalogue']['checkedAt']);
        $this->assertSame('https://example.test/opnsense', $facts['catalogue']['source']);
    }

    #[Test]
    public function an_older_build_is_not_current(): void
    {
        $facts = app(FirmwareCatalogue::class)->facts('opnsense', '24.7.9');

        $this->assertFalse($facts['current']);
        $this->assertFalse($facts['endOfSupport']);
    }

    #[Test]
    public function an_unsupported_series_is_end_of_support_even_with_a_latest_version(): void
    {
        $facts = app(FirmwareCatalogue::class)->facts('opnsense', '23.1.1');

        $this->assertFalse($facts['current']);
        $this->assertTrue($facts['endOfSupport']);
        $this->assertSame('2024-07-31', $facts['eolDate']);
    }

    #[Test]
    public function an_elapsed_eol_date_is_end_of_support(): void
    {
        $facts = app(FirmwareCatalogue::class)->facts('opnsense', '24.1.10');

        $this->assertTrue($facts['endOfSupport']);
        $this->assertSame('2025-01-01', $facts['eolDate']);
    }

    #[Test]
    public function an_unknown_series_returns_no_facts(): void
    {
        $this->assertSame([], app(FirmwareCatalogue::class)->facts('opnsense', '22.7.1'));
        $this->assertSame([], app(FirmwareCatalogue::class)->facts('juniper', '24.7.11'));
    }

    #[Test]
    public function an_explicit_series_wins_over_the_version_prefix(): void
    {
        $entry = app(FirmwareCatalogue::class)->entry('OPNsense', '24.7.11', '24.1');

        $this->assertNotNull($entry);
        $this->assertSame('24.1', $entry['series']);
        $this->assertSame('24.1.10', $entry['latest']);
    }
}
