<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $label = collect(config('data_classification.common', []))
            ->firstWhere('code', 'non_sensitive');

        if (! is_array($label)) {
            return;
        }

        $now = now();

        DB::table('data_classifications')->updateOrInsert(
            ['code' => 'non_sensitive'],
            [
                'label' => $label['label'],
                'level' => $label['level'],
                'description' => $label['description'] ?? null,
                'industries' => null,
                'is_system' => true,
                'updated_at' => $now,
                'created_at' => $now,
            ],
        );
    }

    public function down(): void
    {
        DB::table('data_classifications')->where('code', 'non_sensitive')->delete();
    }
};
