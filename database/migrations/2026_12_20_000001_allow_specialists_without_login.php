<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

// أخصائي بالاسم والجوال بس (بدون حساب دخول): الهوية والإيميل صاروا اختياريين + علامة "أخصائي"
// آمنة للتشغيل أكتر من مرة.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('employees')) return;

        if (!Schema::hasColumn('employees', 'is_specialist')) {
            Schema::table('employees', fn(Blueprint $t) => $t->boolean('is_specialist')->default(false));
        }

        if (DB::getDriverName() !== 'mysql') return;
        foreach (['national_id', 'email'] as $column) {
            $row = DB::selectOne(
                'SELECT IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['employees', $column]
            );
            if ($row && $row->n !== 'YES') DB::statement("ALTER TABLE `employees` MODIFY `$column` VARCHAR(255) NULL");
        }
    }

    public function down(): void
    {
        // الهوية والإيميل بيضلوا اختياريين — ما في قيمة صحيحة نحطها للي بدون
        if (Schema::hasColumn('employees', 'is_specialist')) {
            Schema::table('employees', fn(Blueprint $t) => $t->dropColumn('is_specialist'));
        }
    }
};
