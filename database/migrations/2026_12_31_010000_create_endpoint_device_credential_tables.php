<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('endpoint_enrollment_tokens')) {
            Schema::create('endpoint_enrollment_tokens', function (Blueprint $table) {
                $table->id();
                $table->string('client_id', 64);
                $table->string('asset_identifier', 255);
                $table->char('token_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['client_id', 'asset_identifier', 'used_at']);
                $table->index('expires_at');
            });
        }

        if (! Schema::hasTable('endpoint_devices')) {
            Schema::create('endpoint_devices', function (Blueprint $table) {
                $table->id();
                $table->string('client_id', 64);
                $table->string('asset_identifier', 255);
                $table->string('hostname', 255)->nullable();
                $table->string('os', 64)->nullable();
                $table->string('os_version', 128)->nullable();
                $table->string('arch', 32)->nullable();
                $table->string('alg', 64);
                $table->string('ed25519_public_key', 255);
                $table->text('mldsa65_public_key');
                $table->string('status', 24)->default('active');
                $table->timestamp('enrolled_at');
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->string('revoke_reason', 255)->nullable();
                $table->timestamps();

                $table->index(['client_id', 'asset_identifier', 'status']);
                $table->index(['status', 'last_seen_at']);
            });
        }

        if (! Schema::hasTable('endpoint_agent_credentials')) {
            Schema::create('endpoint_agent_credentials', function (Blueprint $table) {
                $table->id();
                $table->foreignId('endpoint_device_id')->constrained('endpoint_devices')->cascadeOnDelete();
                $table->char('token_hash', 64)->unique();
                $table->json('abilities');
                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();
                $table->foreignId('rotated_from_id')->nullable()->constrained('endpoint_agent_credentials')->nullOnDelete();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();

                $table->index(['endpoint_device_id', 'revoked_at', 'expires_at']);
            });
        }

        if (! Schema::hasTable('endpoint_agent_nonces')) {
            Schema::create('endpoint_agent_nonces', function (Blueprint $table) {
                $table->id();
                $table->foreignId('endpoint_device_id')->constrained('endpoint_devices')->cascadeOnDelete();
                $table->foreignId('endpoint_agent_credential_id')->constrained('endpoint_agent_credentials')->cascadeOnDelete();
                $table->char('nonce_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->timestamps();

                $table->index(['endpoint_device_id', 'used_at', 'expires_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('endpoint_agent_nonces');
        Schema::dropIfExists('endpoint_agent_credentials');
        Schema::dropIfExists('endpoint_devices');
        Schema::dropIfExists('endpoint_enrollment_tokens');
    }
};
