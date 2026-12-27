<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR 0072 Phase 3: typed evidence relationships, durable governance
 * decisions, finding state history, legal holds, deletion jobs and artifact
 * disposal metadata.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evidence_relationships')) {
            Schema::create('evidence_relationships', function (Blueprint $table) {
                $table->id();
                $table->morphs('from');
                $table->morphs('to');
                $table->string('type', 32);
                $table->timestamp('valid_from')->nullable();
                $table->timestamp('valid_to')->nullable();
                $table->string('confidence', 16)->nullable();
                $table->text('rationale')->nullable();
                $table->nullableMorphs('created_by');
                $table->timestamps();

                $table->index(['type', 'valid_to']);
            });
        }

        if (! Schema::hasTable('decisions')) {
            Schema::create('decisions', function (Blueprint $table) {
                $table->id();
                $table->string('decision_type', 32);
                $table->nullableMorphs('subject');
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('authority', 128)->nullable();
                $table->timestamp('decided_at');
                $table->text('rationale');
                $table->json('scope')->nullable();
                $table->foreignId('supporting_evidence_id')
                    ->nullable()
                    ->constrained('evidence_records')
                    ->nullOnDelete();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('review_at')->nullable();
                $table->unsignedBigInteger('previous_decision_id')->nullable()->index();
                $table->timestamps();

                $table->index(['decision_type', 'decided_at']);
            });
        }

        if (! Schema::hasTable('finding_histories')) {
            Schema::create('finding_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('finding_id')->constrained('findings')->cascadeOnDelete();
                $table->string('status', 32);
                $table->string('severity', 16)->nullable();
                $table->unsignedBigInteger('owner_id')->nullable();
                $table->timestamp('due_at')->nullable();
                $table->text('reason')->nullable();
                $table->foreignId('changed_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->json('metadata')->nullable();
                $table->timestamp('recorded_at');
                $table->timestamps();

                $table->index(['finding_id', 'recorded_at']);
            });
        }

        if (! Schema::hasTable('legal_holds')) {
            Schema::create('legal_holds', function (Blueprint $table) {
                $table->id();
                $table->foreignId('evidence_record_id')
                    ->nullable()
                    ->constrained('evidence_records')
                    ->restrictOnDelete();
                $table->foreignId('evidence_artifact_id')
                    ->nullable()
                    ->constrained('evidence_artifacts')
                    ->restrictOnDelete();
                $table->text('reason');
                $table->string('authority', 255)->nullable();
                $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('starts_at');
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('released_at')->nullable();
                $table->foreignId('released_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('release_reason')->nullable();
                $table->timestamps();

                $table->index(['evidence_record_id', 'released_at']);
                $table->index(['evidence_artifact_id', 'released_at']);
            });
        }

        if (! Schema::hasTable('deletion_jobs')) {
            Schema::create('deletion_jobs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('policy_id')
                    ->nullable()
                    ->constrained('evidence_retention_policies')
                    ->nullOnDelete();
                $table->string('status', 16)->default('pending');
                $table->boolean('dry_run')->default(false);
                $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('scheduled_for')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->unsignedInteger('items_checked')->default(0);
                $table->unsignedInteger('items_deleted')->default(0);
                $table->unsignedInteger('items_skipped')->default(0);
                $table->text('error')->nullable();
                $table->json('details')->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
            });
        }

        Schema::table('evidence_artifacts', function (Blueprint $table) {
            if (! Schema::hasColumn('evidence_artifacts', 'disposed_at')) {
                $table->timestamp('disposed_at')->nullable();
            }
            if (! Schema::hasColumn('evidence_artifacts', 'disposal_method')) {
                $table->string('disposal_method', 32)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('evidence_artifacts', function (Blueprint $table) {
            foreach (['disposed_at', 'disposal_method'] as $column) {
                if (Schema::hasColumn('evidence_artifacts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('deletion_jobs');
        Schema::dropIfExists('legal_holds');
        Schema::dropIfExists('finding_histories');
        Schema::dropIfExists('decisions');
        Schema::dropIfExists('evidence_relationships');
    }
};
