<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approval-gated manual secret checkouts and metadata-only OpenBao audit events.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('secret_checkouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('non_human_identity_id')->constrained('non_human_identities')->cascadeOnDelete();
            $table->string('secret_reference', 512);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24)->default('requested');
            $table->text('reason');
            $table->unsignedSmallInteger('token_ttl_minutes')->default(5);
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('authorization_expires_at')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('openbao_policy_name', 128)->nullable();
            $table->text('openbao_accessor')->nullable();
            $table->text('decision_notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'authorization_expires_at']);
            $table->index(['non_human_identity_id', 'status']);
        });

        Schema::create('openbao_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('audit_request_id', 191)->unique();
            $table->timestamp('occurred_at');
            $table->string('operation', 16);
            $table->string('path', 255);
            $table->boolean('allowed')->default(false);
            $table->string('token_display_name', 191)->nullable();
            $table->json('token_policies')->nullable();
            $table->string('token_accessor_hash', 191)->nullable();
            $table->string('remote_address', 64)->nullable();
            $table->string('actor_class', 32)->default('unknown');
            $table->string('event_sha256', 64);
            $table->foreignId('secret_checkout_id')->nullable()->constrained('secret_checkouts')->nullOnDelete();
            $table->timestamps();

            $table->index(['occurred_at', 'actor_class']);
            $table->index(['path', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('openbao_audit_events');
        Schema::dropIfExists('secret_checkouts');
    }
};
