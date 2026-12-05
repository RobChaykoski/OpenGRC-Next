<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outcome_metric_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('metric_key', 100);
            $table->decimal('value', 10, 2)->nullable();
            $table->unsignedInteger('numerator')->nullable();
            $table->unsignedInteger('denominator')->nullable();
            $table->string('unit', 20)->nullable();
            $table->string('status', 20);
            $table->boolean('stale')->default(false);
            $table->timestamp('as_of')->nullable();
            $table->unsignedInteger('freshness_hours')->nullable();
            $table->json('source_keys')->nullable();
            $table->json('evidence_record_ids')->nullable();
            $table->json('breakdown')->nullable();
            $table->string('definition_version', 20)->default('1');
            $table->timestamp('computed_at');

            $table->index(['metric_key', 'computed_at']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outcome_metric_snapshots');
    }
};
