<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Record the corrected checksums for two migrations that could never run on
 * MySQL: one generated an index name over 64 characters and the other put a
 * utf8mb4 path column over the 3072-byte index limit. SQLite installations
 * applied the earlier file text, so their checksum rows need the new value.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('migrations') || ! Schema::hasColumn('migrations', 'checksum')) {
            return;
        }

        $files = [
            '2026_11_17_060000_create_policy_readiness_tables' => database_path('migrations/2026_11_17_060000_create_policy_readiness_tables.php'),
            '2026_11_23_100100_create_model_artifact_files_table' => database_path('migrations/2026_11_23_100100_create_model_artifact_files_table.php'),
        ];

        foreach ($files as $name => $path) {
            if (! is_file($path)) {
                continue;
            }

            DB::table('migrations')
                ->where('migration', $name)
                ->update(['checksum' => hash_file('sha256', $path)]);
        }
    }

    public function down(): void
    {
        // The previous checksums cannot be reconstructed after the file text
        // changed; rollback restores the previous release's code and manifest.
    }
};
