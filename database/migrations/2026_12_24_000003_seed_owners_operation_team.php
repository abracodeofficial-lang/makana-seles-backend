<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// أول أعضاء فريق أوبريشن الملاك. الاسم لازم يطابق موظف نشط واحد بس، وإلا منتركه للمدير يضيفه من اللوحة
return new class extends Migration
{
    public function up(): void
    {
        foreach (['طارق', 'خلود', 'عبير'] as $i => $name) {
            $rows = DB::table('employees')->leftJoin('departments', 'departments.id', '=', 'employees.department_id')
                ->whereNull('employees.deleted_at')->where('employees.status', 'نشط')
                ->where(fn($q) => $q->where('employees.full_name', $name)->orWhere('employees.full_name', 'like', "$name %"))
                ->get(['employees.id', 'employees.job_title', 'departments.name as department']);

            // أكتر من واحد بنفس الاسم: اللي قسمه أو مسماه فيه "ملاك"
            $match = $rows->count() > 1
                ? $rows->filter(fn($e) => str_contains("{$e->department} {$e->job_title}", 'ملاك'))->values()
                : $rows;

            if ($match->count() === 1) DB::table('employees')->where('id', $match[0]->id)->update(['is_owners_operation' => true]);
            // بدون أسماء: سجل النشر على GitHub عام
            echo "owners-team #" . ($i + 1) . ": found {$rows->count()}, " . ($match->count() === 1 ? 'added' : 'skipped') . "\n";
        }
    }

    public function down(): void {}
};
