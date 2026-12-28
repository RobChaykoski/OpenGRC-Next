<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('api_conversation_events')) {
            return;
        }

        Schema::create('api_conversation_events', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 16);
            $table->string('source_app', 64);
            $table->string('target_app', 64)->nullable();
            $table->string('method', 12);
            $table->string('path', 512);
            $table->string('host', 255)->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->boolean('success')->default(false);
            $table->string('error_class', 128)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['occurred_at']);
            $table->index(['direction', 'occurred_at']);
            $table->index(['target_app', 'occurred_at']);
            $table->index(['success', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_conversation_events');
    }
};
