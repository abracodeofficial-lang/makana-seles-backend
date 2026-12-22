<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// رسائل واتساب صار إلها صلاحية لحالها: كل مجموعة كانت بتشوفها (ملاك أو مهتمين) بتضل، ما عدا فريق أوبريشن المهتمين
return new class extends Migration
{
    public function up(): void
    {
        $cols = ['can_view', 'can_add', 'can_edit', 'can_delete', 'can_export', 'can_approve'];

        foreach (DB::table('permission_groups')->get(['id', 'name']) as $g) {
            $rows = fn() => DB::table('permission_group_pages')->where('permission_group_id', $g->id);
            if ($rows()->where('page_key', 'broadcast')->exists()) continue;

            $admin = $g->name === 'مدير النظام'
                || $rows()->where('page_key', 'roles')->where('can_view', 1)->where('can_edit', 1)->where('can_delete', 1)->exists();
            $had = $g->name !== 'فريق أوبريشن المهتمين'
                && $rows()->whereIn('page_key', ['owners', 'leads'])->where('can_view', 1)->exists();

            DB::table('permission_group_pages')->insert([
                'permission_group_id' => $g->id, 'page_key' => 'broadcast', 'page_name' => 'رسائل واتساب',
                'created_at' => now(), 'updated_at' => now(),
            ] + array_fill_keys($cols, $admin || $had ? 1 : 0));
        }
    }

    public function down(): void
    {
        DB::table('permission_group_pages')->where('page_key', 'broadcast')->delete();
    }
};
