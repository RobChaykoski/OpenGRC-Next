<?php

namespace Tests\Unit\Stig;

use App\Services\Stig\CciMap;
use Tests\TestCase;

class CciMapTest extends TestCase
{
    public function test_it_reads_the_shipped_disa_map_case_insensitively(): void
    {
        $map = app(CciMap::class);

        $this->assertSame(['SC-2'], $map->controls('CCI-001082'));
        $this->assertSame(['SC-2'], $map->controls('cci-001082'));
        $this->assertSame([], $map->controls('CCI-999999'));
        $this->assertSame([], $map->controls(''));
    }

    public function test_configuration_entries_extend_the_shipped_map(): void
    {
        config(['stig.cci_controls' => ['CCI-001082' => ['SC-7']]]);

        $codes = app(CciMap::class)->controls('CCI-001082');

        $this->assertContains('SC-2', $codes);
        $this->assertContains('SC-7', $codes);
    }

    public function test_without_the_file_only_configuration_is_used(): void
    {
        config([
            'stig.cci_file' => null,
            'stig.cci_controls' => ['CCI-001082' => ['SC-2']],
        ]);

        $map = app(CciMap::class);

        $this->assertSame(['SC-2'], $map->controls('CCI-001082'));
        $this->assertSame([], $map->controls('CCI-000052'));
    }
}
