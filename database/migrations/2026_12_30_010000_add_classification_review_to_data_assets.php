<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Separate a catalog-suggested classification from a human-confirmed one.
 *
 * Existing OpenMetadata-mirrored labels came from the initial metadata
 * baseline, not a business sign-off, so they start as `suggested`. Manually
 * registered assets keep their existing label as `confirmed`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_assets', function (Blueprint $table): void {
            if (! Schema::hasColumn('data_assets', 'classification_source')) {
                $table->string('classification_source', 191)->nullable()->after('classification_id');
            }

            if (! Schema::hasColumn('data_assets', 'classification_status')) {
                $table->string('classification_status', 16)->nullable()->after('classification_source');
            }

            if (! Schema::hasColumn('data_assets', 'classification_reviewed_at')) {
                $table->timestamp('classification_reviewed_at')->nullable()->after('classification_status');
            }

            if (! Schema::hasColumn('data_assets', 'classification_reviewed_by')) {
                $table->unsignedBigInteger('classification_reviewed_by')->nullable()->after('classification_reviewed_at');
            }
        });

        Schema::table('data_assets', function (Blueprint $table): void {
            try {
                $table->index(['classification_status', 'is_active'], 'data_assets_classification_status_idx');
            } catch (Throwable) {
                // Index already exists on a re-run.
            }
        });

        DB::table('data_assets')
            ->where('code', 'like', 'OM-%')
            ->whereNotNull('classification_id')
            ->whereNull('classification_status')
            ->update([
                'classification_status' => 'suggested',
                'classification_source' => 'openmetadata',
            ]);

        DB::table('data_assets')
            ->where('code', 'not like', 'OM-%')
            ->whereNotNull('classification_id')
            ->whereNull('classification_status')
            ->update([
                'classification_status' => 'confirmed',
            ]);
    }

    public function down(): void
    {
        Schema::table('data_assets', function (Blueprint $table): void {
            try {
                $table->dropIndex('data_assets_classification_status_idx');
            } catch (Throwable) {
                // Index already removed.
            }

            foreach ([
                'classification_reviewed_by',
                'classification_reviewed_at',
                'classification_status',
                'classification_source',
            ] as $column) {
                if (Schema::hasColumn('data_assets', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
