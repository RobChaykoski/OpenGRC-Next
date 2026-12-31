<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('endpoint_update_jobs')) {
            return;
        }

        Schema::create('endpoint_update_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64);
            $table->string('asset_identifier', 255);
            $table->string('hostname', 255)->nullable();
            $table->string('kind', 32);
            $table->json('identifiers');
            $table->string('status', 24)->default('pending_approval');
            $table->text('reason');
            $table->timestamp('maintenance_after')->nullable();
            $table->timestamp('maintenance_before')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'asset_identifier', 'status']);
            $table->index(['status', 'maintenance_after', 'maintenance_before']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('endpoint_update_jobs');
    }
};
