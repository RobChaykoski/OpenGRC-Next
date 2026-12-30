<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table): void {
            $table->string('backup_target', 255)->nullable()->after('maintenance_notes');
            $table->string('backup_schedule', 100)->nullable()->after('backup_target');
            $table->unsignedSmallInteger('backup_retention_days')->nullable()->after('backup_schedule');
            $table->timestamp('last_backup_at')->nullable()->after('backup_retention_days');
            $table->timestamp('last_restore_test_at')->nullable()->after('last_backup_at');
            $table->string('backup_status', 32)->nullable()->after('last_restore_test_at');
            $table->string('backup_checksum_sha256', 64)->nullable()->after('backup_status');
            $table->unsignedInteger('rotation_days')->nullable()->after('backup_checksum_sha256');
            $table->date('last_rotated_at')->nullable()->after('rotation_days');
            $table->date('next_rotation_at')->nullable()->after('last_rotated_at');

            $table->index('backup_status');
            $table->index('next_rotation_at');
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table): void {
            foreach ([
                'backup_target',
                'backup_schedule',
                'backup_retention_days',
                'last_backup_at',
                'last_restore_test_at',
                'backup_status',
                'backup_checksum_sha256',
                'rotation_days',
                'last_rotated_at',
                'next_rotation_at',
            ] as $column) {
                if (Schema::hasColumn('assets', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
