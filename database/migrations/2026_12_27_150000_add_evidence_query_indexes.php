<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the latest-evidence and validation-history lookups indexed as hourly
 * collection grows the append-only ledger.
 *
 * The coverage report and validator select the newest record per external id
 * by evidence type, and the validator looks up the previous result for one
 * rule and host before writing a new history row. Without these indexes those
 * queries scan the whole growing history on every scheduled run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('evidence_records') && ! Schema::hasIndex('evidence_records', 'evidence_records_type_external_collected_index')) {
            Schema::table('evidence_records', function (Blueprint $table) {
                $table->index(
                    ['evidence_type', 'external_id', 'collected_at', 'id'],
                    'evidence_records_type_external_collected_index',
                );
            });
        }

        if (Schema::hasTable('control_validations')) {
            if (! Schema::hasIndex('control_validations', 'control_validations_rule_asset_id_index')) {
                Schema::table('control_validations', function (Blueprint $table) {
                    $table->index(
                        ['rule_id', 'asset_id', 'id'],
                        'control_validations_rule_asset_id_index',
                    );
                });
            }

            if (! Schema::hasIndex('control_validations', 'control_validations_rule_identifier_id_index')) {
                Schema::table('control_validations', function (Blueprint $table) {
                    $table->index(
                        ['rule_id', 'asset_identifier', 'id'],
                        'control_validations_rule_identifier_id_index',
                    );
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('control_validations')) {
            if (Schema::hasIndex('control_validations', 'control_validations_rule_asset_id_index')) {
                Schema::table('control_validations', function (Blueprint $table) {
                    $table->dropIndex('control_validations_rule_asset_id_index');
                });
            }

            if (Schema::hasIndex('control_validations', 'control_validations_rule_identifier_id_index')) {
                Schema::table('control_validations', function (Blueprint $table) {
                    $table->dropIndex('control_validations_rule_identifier_id_index');
                });
            }
        }

        if (Schema::hasTable('evidence_records') && Schema::hasIndex('evidence_records', 'evidence_records_type_external_collected_index')) {
            Schema::table('evidence_records', function (Blueprint $table) {
                $table->dropIndex('evidence_records_type_external_collected_index');
            });
        }
    }
};
