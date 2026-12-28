<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evidence_records', function (Blueprint $table) {
            $table->dropUnique('evidence_records_client_external_unique');
            $table->unique(
                ['client_id', 'external_id', 'collected_at'],
                'evidence_records_client_external_collected_unique'
            );
            $table->index(
                ['client_id', 'external_id', 'payload_sha256'],
                'evidence_records_client_external_sha_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('evidence_records', function (Blueprint $table) {
            $table->dropUnique('evidence_records_client_external_collected_unique');
            $table->dropIndex('evidence_records_client_external_sha_index');
            $table->unique(['client_id', 'external_id'], 'evidence_records_client_external_unique');
        });
    }
};
