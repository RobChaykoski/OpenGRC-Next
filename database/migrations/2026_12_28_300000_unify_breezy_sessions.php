<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('breezy_sessions')) {
            return;
        }

        $groups = DB::table('breezy_sessions')
            ->select('authenticatable_type', 'authenticatable_id')
            ->groupBy('authenticatable_type', 'authenticatable_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table('breezy_sessions')
                ->where('authenticatable_type', $group->authenticatable_type)
                ->where('authenticatable_id', $group->authenticatable_id)
                ->get();

            $keep = $rows->sortByDesc(function (object $row): string {
                $confirmed = $row->two_factor_confirmed_at !== null ? '1' : '0';

                return $confirmed
                    .str_pad((string) $row->two_factor_confirmed_at, 30, '0')
                    .str_pad((string) $row->id, 20, '0');
            })->first();

            if ($keep === null) {
                continue;
            }

            DB::table('breezy_sessions')
                ->where('authenticatable_type', $group->authenticatable_type)
                ->where('authenticatable_id', $group->authenticatable_id)
                ->where('id', '!=', $keep->id)
                ->delete();
        }
    }

    public function down(): void
    {
        // Deleted panel-scoped duplicates cannot be restored; the shared
        // session model replaces them going forward.
    }
};
