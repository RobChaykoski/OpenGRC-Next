<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_assets', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('applications')->nullOnDelete();
            $table->foreignId('classification_id')->nullable()->constrained('data_classifications')->nullOnDelete();
            $table->unsignedTinyInteger('sensitivity')->nullable();
            $table->unsignedBigInteger('record_count')->nullable();
            $table->json('data_types')->nullable();
            $table->string('exposure', 32)->default('unknown');
            $table->json('jurisdictions')->nullable();
            $table->json('regulatory_regimes')->nullable();
            $table->unsignedTinyInteger('business_criticality')->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('last_reviewed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'exposure']);
            $table->index('record_count');
        });

        Schema::create('data_asset_vendor', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('data_asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('purpose')->nullable();
            $table->timestamps();

            $table->unique(['data_asset_id', 'vendor_id']);
        });

        Schema::create('data_asset_implementation', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('data_asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('implementation_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['data_asset_id', 'implementation_id']);
        });

        Schema::create('data_asset_risk', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('data_asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('risk_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['data_asset_id', 'risk_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_asset_risk');
        Schema::dropIfExists('data_asset_implementation');
        Schema::dropIfExists('data_asset_vendor');
        Schema::dropIfExists('data_assets');
    }
};
