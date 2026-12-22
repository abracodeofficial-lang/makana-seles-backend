<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};

// مراحل رحلة العميل صارت خمسة: معلومات واستفسارات ← زيارة ← تفاهم وتفاوض ← حجز ← بيع
// العمود بجدول المهتمين كان enum بالمراحل القديمة، لازم يصير نص قبل نقل القيم. آمنة لو انعادت.
return new class extends Migration
{
    private const MAP = [
        'تواصل' => 'معلومات واستفسارات',
        'إقناع' => 'تفاهم وتفاوض',
        'تفاوض' => 'تفاهم وتفاوض',
        'تفاهم' => 'تفاهم وتفاوض',
    ];

    public function up(): void
    {
        if (Schema::hasColumn('leads', 'specialist_stage') && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `leads` MODIFY `specialist_stage` VARCHAR(255) NULL');
        }
        foreach (['leads', 'lead_requests'] as $table) {
            if (!Schema::hasColumn($table, 'specialist_stage')) continue;
            foreach (self::MAP as $old => $new) {
                DB::table($table)->where('specialist_stage', $old)->update(['specialist_stage' => $new]);
            }
        }
    }

    public function down(): void {}
};
