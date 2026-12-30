<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};

// أهداف لوحتي (الملاك): التواصل 100%، الموافقة 30%، الإضافة 15% — بتتعدّل من الإعدادات
return new class extends Migration
{
    private const TARGETS = ['owner_contact' => 100, 'owner_approval' => 30, 'owner_added' => 15];

    public function up(): void
    {
        if (!Schema::hasTable('board_targets')) return;
        foreach (self::TARGETS as $key => $percent) {
            DB::table('board_targets')->insertOrIgnore(['key' => $key, 'percent' => $percent, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('board_targets')) DB::table('board_targets')->whereIn('key', array_keys(self::TARGETS))->delete();
    }
};
