<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('language_layers', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20)->unique();
            $table->string('name');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        $now = now();

        DB::table('language_layers')->insert([
            ['key' => 'business', 'name' => 'Business', 'sort' => 10, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'operational', 'name' => 'Operational', 'sort' => 20, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'technical', 'name' => 'Technical', 'sort' => 30, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'compliance', 'name' => 'Compliance', 'sort' => 40, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('practices', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('slug', 120)->unique();
            $table->string('name');
            $table->string('category', 80);
            $table->string('status', 20)->default('draft');
            $table->string('effort', 20)->nullable();
            $table->string('impact', 20)->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('language_score')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['category', 'status']);
        });

        Schema::create('language_contents', function (Blueprint $table) {
            $table->id();
            $table->morphs('describable');
            $table->foreignId('language_layer_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 10)->default('en');
            $table->string('title');
            $table->text('description')->nullable();
            $table->json('content')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(
                ['describable_type', 'describable_id', 'language_layer_id', 'locale'],
                'language_contents_unique'
            );
        });

        Schema::create('practice_control', function (Blueprint $table) {
            $table->id();
            $table->foreignId('practice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('control_id')->constrained()->cascadeOnDelete();
            $table->string('mapping_type', 20)->default('related');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['practice_id', 'control_id']);
        });

        Schema::create('practice_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('practice_id')->constrained()->cascadeOnDelete();
            $table->string('metric_key', 100);
            $table->timestamps();

            $table->unique(['practice_id', 'metric_key']);
        });

        Schema::create('evidence_practice', function (Blueprint $table) {
            $table->id();
            $table->foreignId('practice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('evidence_record_id')->constrained('evidence_records')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['practice_id', 'evidence_record_id']);
        });

        Schema::create('practice_dependencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('practice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('depends_on_practice_id')->constrained('practices')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['practice_id', 'depends_on_practice_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('practice_dependencies');
        Schema::dropIfExists('evidence_practice');
        Schema::dropIfExists('practice_metrics');
        Schema::dropIfExists('practice_control');
        Schema::dropIfExists('language_contents');
        Schema::dropIfExists('practices');
        Schema::dropIfExists('language_layers');
    }
};
