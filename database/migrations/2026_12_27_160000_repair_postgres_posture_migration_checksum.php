<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Record the corrected checksum for the posture-inventory migration.
 *
 * Its PostgreSQL branch changed from Laravel's schema change() (which emits a
 * CHECK inside ALTER COLUMN TYPE and fails) to a named-constraint replacement.
 * SQLite and MySQL/MariaDB installations had already applied the original
 * file text, so update their checksum rows to the current manifest value.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('migrations') || ! Schema::hasColumn('migrations', 'checksum')) {
            return;
        }

        $name = '2026_12_03_190000_add_posture_inventory_fields';
        $path = database_path("migrations/{$name}.php");

        if (! is_file($path)) {
            return;
        }

        DB::table('migrations')
            ->where('migration', $name)
            ->update(['checksum' => hash_file('sha256', $path)]);
    }

    public function down(): void
    {
        // The previous checksum cannot be reconstructed after the file text
        // changed; rollback restores the previous release's code and manifest.
    }
};
