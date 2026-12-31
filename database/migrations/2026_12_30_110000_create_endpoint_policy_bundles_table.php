<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('endpoint_policy_bundles')) {
            return;
        }

        Schema::create('endpoint_policy_bundles', function (Blueprint $table) {
            $table->id();
            $table->string('version', 128)->unique();
            $table->char('payload_sha256', 64);
            $table->json('envelope');
            $table->timestamp('published_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['published_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('endpoint_policy_bundles');
    }
};
