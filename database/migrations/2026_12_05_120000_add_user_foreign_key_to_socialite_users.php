<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Make the socialite link follow the user.
 *
 * The package migration created `user_id` without a foreign key, so deleting a
 * user left a link that could be picked up again. Remove any existing orphans,
 * then add a cascading key where the table exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('socialite_users') || ! Schema::hasTable('users')) {
            return;
        }

        DB::table('socialite_users')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'socialite_users.user_id');
            })
            ->delete();

        if ($this->hasUserForeignKey()) {
            return;
        }

        Schema::table('socialite_users', function (Blueprint $table): void {
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('socialite_users') || ! $this->hasUserForeignKey()) {
            return;
        }

        Schema::table('socialite_users', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
        });
    }

    private function hasUserForeignKey(): bool
    {
        foreach (Schema::getForeignKeys('socialite_users') as $foreignKey) {
            if (in_array('user_id', $foreignKey['columns'] ?? [], true)
                && ($foreignKey['foreign_table'] ?? null) === 'users') {
                return true;
            }
        }

        return false;
    }
};
