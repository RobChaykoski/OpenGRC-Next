<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('evidence_retirements')) {
            return;
        }

        Schema::create('evidence_retirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_id')->constrained('evidence_sources')->cascadeOnDelete();
            $table->string('external_id', 191);
            $table->string('reason', 500);
            $table->foreignId('retired_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('retired_at');
            $table->timestamps();

            $table->unique(['source_id', 'external_id'], 'evidence_retirements_source_external_unique');
            $table->index('retired_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evidence_retirements');
    }
};
