<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};

// طارق بيشوف لوحتي (الملاك) بس: استثناء فردي بيسكّر عنه صفحة الملاك (بيتغيّر من صفحة الأدوار والصلاحيات)
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('employee_permission_overrides') || !Schema::hasColumn('employees', 'is_owners_operation')) return;

        $ids = DB::table('employees')->whereNull('deleted_at')->where('status', 'نشط')->where('is_owners_operation', true)
            ->where(fn($q) => $q->where('full_name', 'طارق')->orWhere('full_name', 'like', 'طارق %'))->pluck('id');
        if ($ids->count() === 1) {
            DB::table('employee_permission_overrides')->updateOrInsert(
                ['employee_id' => $ids[0], 'page_key' => 'owners'],
                ['can_view' => false, 'can_export' => false, 'updated_at' => now()],
            );
        }
        echo 'owners-page hidden: ' . ($ids->count() === 1 ? 'done' : "skipped, found {$ids->count()}") . "\n";
    }

    public function down(): void {}
};
