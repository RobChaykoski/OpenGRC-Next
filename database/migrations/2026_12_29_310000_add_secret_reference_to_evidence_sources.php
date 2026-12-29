<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evidence_sources', function (Blueprint $table) {
            $table->string('secret_reference', 512)->nullable()->after('configuration');
        });
    }

    public function down(): void
    {
        Schema::table('evidence_sources', function (Blueprint $table) {
            $table->dropColumn('secret_reference');
        });
    }
};
