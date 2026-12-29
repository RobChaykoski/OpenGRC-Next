<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_catalog_reviews', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 32)->default('openmetadata');
            $table->string('external_key');
            $table->string('service_name');
            $table->string('database_name');
            $table->string('status', 32);
            $table->foreignId('data_asset_id')->nullable()->constrained('data_assets')->nullOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('suggestion')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'external_key']);
            $table->index(['source', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_catalog_reviews');
    }
};
