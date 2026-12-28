<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_status_snapshots')) {
            Schema::create('service_status_snapshots', function (Blueprint $table) {
                $table->id();
                $table->string('service_key', 64)->unique();
                $table->string('status', 16);
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->unsignedInteger('latency_ms')->nullable();
                $table->string('error_message', 500)->nullable();
                $table->timestamp('checked_at');
                $table->timestamps();

                $table->index(['status', 'checked_at']);
            });
        }

        if (! Schema::hasTable('command_centre_actions')) {
            Schema::create('command_centre_actions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('action', 64);
                $table->string('service_key', 64)->nullable();
                $table->string('outcome', 16);
                $table->string('detail', 500)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['action', 'created_at']);
                $table->index(['service_key', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('command_centre_actions');
        Schema::dropIfExists('service_status_snapshots');
    }
};
