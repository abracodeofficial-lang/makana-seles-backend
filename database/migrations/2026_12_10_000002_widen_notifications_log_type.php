<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // نوع الإشعار كان enum بـ4 قيم بس (نجاح/تحذير/معلومة/خطأ)، فإشعارات "مهتم" و"حجز" كانت بتفشل
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE notifications_log MODIFY `type` VARCHAR(40) NOT NULL DEFAULT 'معلومة'");
        }
    }

    public function down(): void {}
};
