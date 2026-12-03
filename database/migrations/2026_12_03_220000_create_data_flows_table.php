<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_flows', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->foreignId('data_asset_id')->constrained()->cascadeOnDelete();
            $table->string('source_type');
            $table->unsignedBigInteger('source_id');
            $table->string('target_type');
            $table->unsignedBigInteger('target_id');
            $table->string('direction', 16)->default('outbound');
            $table->string('method', 16)->default('api');
            $table->string('frequency', 16)->default('daily');
            $table->unsignedBigInteger('records_per_month')->nullable();
            $table->boolean('encrypted')->nullable();
            $table->string('encryption_protocol', 64)->nullable();
            $table->string('purpose')->nullable();
            $table->string('provenance', 16)->default('declared');
            $table->date('last_verified_at')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['source_type', 'source_id']);
            $table->index(['target_type', 'target_id']);
            $table->index(['data_asset_id', 'is_active']);
            $table->index('records_per_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_flows');
    }
};
