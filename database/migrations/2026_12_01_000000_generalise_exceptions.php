<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generalise exceptions beyond policy exceptions.
 *
 * ADR 0024 scoped phase 1 to policies and called the other subjects later,
 * separate scopes. ADR 0061 supersedes that limit with one register whose
 * subject is a closed list: policy, control, vendor, asset or risk.
 *
 * The table is renamed so the record is not named after one of its subjects.
 * `policy_id` stays as a nullable compatibility column for reports that already
 * read it; it mirrors the subject for policy-scoped rows.
 */
return new class extends Migration
{
    private const POLICY = 'App\\Models\\Policy';

    public function up(): void
    {
        if (Schema::hasTable('policy_exceptions') && ! Schema::hasTable('exceptions')) {
            Schema::rename('policy_exceptions', 'exceptions');
        }

        if (! Schema::hasTable('exceptions')) {
            return;
        }

        if (! Schema::hasColumn('exceptions', 'subject_type')) {
            Schema::table('exceptions', function (Blueprint $table) {
                $table->nullableMorphs('subject');
            });
        }

        if (Schema::hasColumn('exceptions', 'policy_id')) {
            Schema::table('exceptions', function (Blueprint $table) {
                $table->unsignedBigInteger('policy_id')->nullable()->change();
            });

            DB::table('exceptions')
                ->whereNull('subject_type')
                ->whereNotNull('policy_id')
                ->update([
                    'subject_type' => self::POLICY,
                    'subject_id' => DB::raw('policy_id'),
                ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('exceptions')) {
            return;
        }

        // Rolling back to the policy-only model discards exceptions that were
        // created for the other subjects after this migration. The register
        // reports them; they are not silently converted into policy exceptions.
        DB::table('exceptions')
            ->whereNotNull('subject_type')
            ->where('subject_type', '!=', self::POLICY)
            ->delete();

        if (Schema::hasColumn('exceptions', 'subject_type')) {
            Schema::table('exceptions', function (Blueprint $table) {
                $table->dropIndex(['subject_type', 'subject_id']);
                $table->dropColumn(['subject_type', 'subject_id']);
            });
        }

        if (! Schema::hasTable('policy_exceptions')) {
            Schema::rename('exceptions', 'policy_exceptions');
        }
    }
};
