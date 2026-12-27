<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR 0072 Phase 2: versioned assessment runs, typed result-to-evidence links
 * and freshness tracking on control results.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assessment_runs')) {
            Schema::create('assessment_runs', function (Blueprint $table) {
                $table->id();
                $table->string('profile', 128)->nullable();
                $table->json('scope')->nullable();
                $table->timestamp('started_at');
                $table->timestamp('completed_at')->nullable();
                $table->string('engine_version', 64);
                $table->string('policy_bundle_version', 128)->nullable();
                $table->timestamp('evidence_cutoff_at')->nullable();
                $table->char('input_manifest_hash', 64)->nullable();
                $table->string('execution_status', 16)->default('running');
                $table->string('trigger_type', 16)->default('manual');
                $table->text('error')->nullable();
                $table->nullableMorphs('initiated_by');
                $table->timestamps();

                $table->index(['execution_status', 'started_at']);
            });
        }

        Schema::table('control_validations', function (Blueprint $table) {
            if (! Schema::hasColumn('control_validations', 'assessment_run_id')) {
                $table->unsignedBigInteger('assessment_run_id')->nullable();
            }
            if (! Schema::hasColumn('control_validations', 'freshness_status')) {
                $table->string('freshness_status', 16)->default('unknown');
            }
        });

        Schema::table('control_validations', function (Blueprint $table) {
            $table->index('assessment_run_id');
            $table->index('freshness_status');
        });

        if (! Schema::hasTable('control_result_evidence')) {
            Schema::create('control_result_evidence', function (Blueprint $table) {
                $table->id();
                $table->foreignId('control_validation_id')
                    ->constrained('control_validations')
                    ->cascadeOnDelete();
                $table->foreignId('evidence_record_id')
                    ->constrained('evidence_records')
                    ->restrictOnDelete();
                $table->string('role', 16);
                $table->text('rationale')->nullable();
                $table->timestamps();

                $table->unique(
                    ['control_validation_id', 'evidence_record_id', 'role'],
                    'control_result_evidence_unique'
                );
                $table->index(['evidence_record_id', 'role']);
            });
        }

        $this->backfillEvidenceLinks();
    }

    public function down(): void
    {
        Schema::dropIfExists('control_result_evidence');

        Schema::table('control_validations', function (Blueprint $table) {
            foreach (['assessment_run_id', 'freshness_status'] as $column) {
                if (Schema::hasColumn('control_validations', $column)) {
                    $table->dropIndex([$column]);
                }
            }
        });

        Schema::table('control_validations', function (Blueprint $table) {
            foreach (['assessment_run_id', 'freshness_status'] as $column) {
                if (Schema::hasColumn('control_validations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('assessment_runs');
    }

    private function backfillEvidenceLinks(): void
    {
        DB::table('control_validations')
            ->whereNotNull('evidence_record_id')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                $now = now();
                $insert = [];

                foreach ($rows as $row) {
                    $insert[] = [
                        'control_validation_id' => $row->id,
                        'evidence_record_id' => $row->evidence_record_id,
                        'role' => in_array($row->status, ['effective', 'failed'], true) ? 'supports' : 'context',
                        'rationale' => 'Primary evidence recorded by the legacy validation result.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($insert !== []) {
                    DB::table('control_result_evidence')->insertOrIgnore($insert);
                }
            });
    }
};
