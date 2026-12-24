<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

// أوبريشن الملاك فريق لحاله، غير أوبريشن المهتمين. المدير بيختارهم من لوحتي (الملاك)
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('employees', 'is_owners_operation')) {
            Schema::table('employees', fn(Blueprint $t) => $t->boolean('is_owners_operation')->default(false));
        }
        // الدخول للوحة صار حسب الفريق مش حسب صلاحية المجموعة
        DB::table('permission_group_pages')->where('page_key', 'owners_board')->delete();
        DB::table('employee_permission_overrides')->where('page_key', 'owners_board')->delete();
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'is_owners_operation')) Schema::table('employees', fn(Blueprint $t) => $t->dropColumn('is_owners_operation'));
    }
};
