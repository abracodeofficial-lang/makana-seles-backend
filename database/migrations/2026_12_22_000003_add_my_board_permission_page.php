<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// لوحتي صار إلها صلاحية لحالها: كل مجموعة بتشوف المهتمين (وكانت بتشوف لوحتي معها) بتضل متل ما هي
return new class extends Migration
{
    public function up(): void
    {
        $cols = ['can_view', 'can_add', 'can_edit', 'can_delete', 'can_export', 'can_approve'];

        foreach (DB::table('permission_groups')->get(['id', 'name']) as $g) {
            $rows = fn() => DB::table('permission_group_pages')->where('permission_group_id', $g->id);
            if ($rows()->where('page_key', 'my_board')->exists()) continue;

            $admin = $g->name === 'مدير النظام'
                || $rows()->where('page_key', 'roles')->where('can_view', 1)->where('can_edit', 1)->where('can_delete', 1)->exists();
            $had = $rows()->where('page_key', 'leads')->where('can_view', 1)->exists();

            DB::table('permission_group_pages')->insert([
                'permission_group_id' => $g->id, 'page_key' => 'my_board', 'page_name' => 'لوحتي',
                'created_at' => now(), 'updated_at' => now(),
            ] + array_fill_keys($cols, $admin || $had ? 1 : 0));
        }
    }

    public function down(): void
    {
        DB::table('permission_group_pages')->where('page_key', 'my_board')->delete();
    }
};
