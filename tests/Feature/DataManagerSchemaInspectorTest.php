<?php

namespace Tests\Feature;

use App\Models\Asset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\DataManager\Services\SchemaInspector;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DataManagerSchemaInspectorTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_column_with_a_database_default_is_not_required(): void
    {
        $required = app(SchemaInspector::class)->getRequiredFields(Asset::class);

        $this->assertArrayNotHasKey('encryption_enabled', $required);
        $this->assertArrayNotHasKey('antivirus_installed', $required);
    }

    #[Test]
    public function a_non_nullable_column_without_a_default_is_still_required(): void
    {
        $required = app(SchemaInspector::class)->getRequiredFields(Asset::class);

        $this->assertArrayHasKey('asset_tag', $required);
        $this->assertArrayHasKey('name', $required);
    }
}
