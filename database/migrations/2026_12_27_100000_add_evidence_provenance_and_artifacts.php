<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR 0072 Phase 1: explicit provenance, quality, classification and retention
 * references on evidence, a first-class artifact table, and source health.
 *
 * Existing evidence records are backfilled conservatively: connector sources
 * are direct, imported sources remain imported, and the existing canonical
 * payload hash counts as verified integrity. The append-only triggers are
 * temporarily removed during the backfill and restored before the migration
 * returns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evidence_retention_policies')) {
            Schema::create('evidence_retention_policies', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->text('description')->nullable();
                $table->unsignedInteger('retention_days')->nullable();
                $table->string('start_event', 32)->default('collected');
                $table->string('disposal_method', 32)->default('delete');
                $table->boolean('legal_hold_precedence')->default(true);
                $table->boolean('is_active')->default(true);
                $table->date('effective_from')->nullable();
                $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['is_active', 'effective_from']);
            });
        }

        if (! Schema::hasTable('evidence_artifacts')) {
            Schema::create('evidence_artifacts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('evidence_record_id')
                    ->nullable()
                    ->constrained('evidence_records')
                    ->restrictOnDelete();
                $table->foreignId('asset_id')->nullable()->constrained('assets')->nullOnDelete();
                $table->string('disk', 32)->default('private');
                $table->string('path')->nullable();
                $table->string('original_name')->nullable();
                $table->string('media_type', 127)->nullable();
                $table->unsignedBigInteger('byte_size')->nullable();
                $table->char('sha256', 64);
                $table->char('canonical_sha256', 64)->nullable();
                $table->string('compression', 32)->nullable();
                $table->string('malware_scan_status', 16)->default('unknown');
                $table->string('quarantine_status', 16)->default('normal');
                $table->string('integrity_status', 16)->default('unverified');
                $table->string('classification', 16)->default('internal');
                $table->foreignId('retention_policy_id')
                    ->nullable()
                    ->constrained('evidence_retention_policies')
                    ->nullOnDelete();
                $table->boolean('legal_hold_status')->default(false);
                $table->timestamps();

                $table->index(['evidence_record_id', 'sha256']);
                $table->index(['malware_scan_status', 'quarantine_status']);
                $table->index(['integrity_status', 'classification']);
            });
        }

        Schema::table('evidence_sources', function (Blueprint $table) {
            if (! Schema::hasColumn('evidence_sources', 'health_status')) {
                $table->string('health_status', 16)->default('unknown');
            }
            if (! Schema::hasColumn('evidence_sources', 'last_attempt_at')) {
                $table->timestamp('last_attempt_at')->nullable();
            }
            if (! Schema::hasColumn('evidence_sources', 'last_successful_at')) {
                $table->timestamp('last_successful_at')->nullable();
            }
        });

        Schema::table('evidence_records', function (Blueprint $table) {
            if (! Schema::hasColumn('evidence_records', 'observed_at')) {
                $table->timestamp('observed_at')->nullable();
            }
            if (! Schema::hasColumn('evidence_records', 'provenance_status')) {
                $table->string('provenance_status', 16)->default('imported');
            }
            if (! Schema::hasColumn('evidence_records', 'quality_status')) {
                $table->string('quality_status', 16)->default('questionable');
            }
            if (! Schema::hasColumn('evidence_records', 'integrity_status')) {
                $table->string('integrity_status', 16)->default('unverified');
            }
            if (! Schema::hasColumn('evidence_records', 'classification')) {
                $table->string('classification', 16)->default('internal');
            }
            if (! Schema::hasColumn('evidence_records', 'retention_policy_id')) {
                $table->unsignedBigInteger('retention_policy_id')->nullable();
            }
        });

        Schema::table('evidence_records', function (Blueprint $table) {
            $table->index('provenance_status');
            $table->index('quality_status');
            $table->index('integrity_status');
            $table->index('classification');
            $table->index('retention_policy_id');
        });

        $this->backfill();
    }

    public function down(): void
    {
        $this->dropEvidenceGuards();

        Schema::table('evidence_records', function (Blueprint $table) {
            foreach (['provenance_status', 'quality_status', 'integrity_status', 'classification', 'retention_policy_id'] as $column) {
                if (Schema::hasColumn('evidence_records', $column)) {
                    $table->dropIndex([$column]);
                }
            }
        });

        Schema::table('evidence_records', function (Blueprint $table) {
            foreach (['observed_at', 'provenance_status', 'quality_status', 'integrity_status', 'classification', 'retention_policy_id'] as $column) {
                if (Schema::hasColumn('evidence_records', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('evidence_sources', function (Blueprint $table) {
            foreach (['health_status', 'last_attempt_at', 'last_successful_at'] as $column) {
                if (Schema::hasColumn('evidence_sources', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('evidence_artifacts');
        Schema::dropIfExists('evidence_retention_policies');

        $this->createEvidenceGuards();
    }

    private function backfill(): void
    {
        DB::table('evidence_sources')
            ->whereNotNull('last_run_at')
            ->update([
                'health_status' => 'healthy',
                'last_attempt_at' => DB::raw('last_run_at'),
                'last_successful_at' => DB::raw('last_run_at'),
            ]);

        $this->dropEvidenceGuards();

        try {
            DB::table('evidence_records')->update([
                'quality_status' => 'valid',
                'integrity_status' => 'verified',
            ]);

            $directSources = DB::table('evidence_sources')
                ->whereIn('type', ['patchmon', 'wazuh', 'openmetadata', 'gophish'])
                ->select('id');

            DB::table('evidence_records')
                ->whereIn('source_id', $directSources)
                ->update(['provenance_status' => 'direct']);
        } finally {
            $this->createEvidenceGuards();
        }
    }

    private function dropEvidenceGuards(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite' || $driver === 'mysql' || $driver === 'mariadb') {
            DB::unprepared('DROP TRIGGER IF EXISTS evidence_records_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS evidence_records_no_delete');
        }
    }

    private function createEvidenceGuards(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared(
                'CREATE TRIGGER evidence_records_no_update
                 BEFORE UPDATE ON evidence_records
                 BEGIN
                     SELECT RAISE(ABORT, \'evidence records are append-only\');
                 END;'
            );
            DB::unprepared(
                'CREATE TRIGGER evidence_records_no_delete
                 BEFORE DELETE ON evidence_records
                 BEGIN
                     SELECT RAISE(ABORT, \'evidence records are append-only\');
                 END;'
            );
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::unprepared(
                "CREATE TRIGGER evidence_records_no_update
                 BEFORE UPDATE ON evidence_records
                 FOR EACH ROW
                 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'evidence records are append-only'"
            );
            DB::unprepared(
                "CREATE TRIGGER evidence_records_no_delete
                 BEFORE DELETE ON evidence_records
                 FOR EACH ROW
                 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'evidence records are append-only'"
            );
        }
    }
};
