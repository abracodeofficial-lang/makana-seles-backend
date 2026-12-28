<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// الكود التجريبي (7xxx / 12xx / F) صار هو كود العقار. القديم RE-2026-xxx محفوظ بـ legacy_property_code،
// وtrial_property_code بيضل زي ما هو بدون استخدام. down() بيرجّع كل شي لقبل التبديل.
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'legacy_property_code')) {
            Schema::table('properties', fn(Blueprint $t) => $t->string('legacy_property_code', 50)->nullable()->index());
        }

        DB::transaction(function () {
            $used = DB::table('properties')->pluck('property_code')->flip()->all();
            $kept = [];
            // الموجود قبل المحذوف، والأقدم أول: لو الكود مكرر بياخده الأقدم
            $rows = DB::table('properties')->whereNull('legacy_property_code')->where('property_code', 'like', 'RE-%')
                ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')->orderBy('id')->get(['id', 'property_code', 'trial_property_code']);
            foreach ($rows as $p) {
                $code = preg_match('/^\s*(F?)\s*([1-7]\d{3})\s*$/i', (string) $p->trial_property_code, $m) ? strtoupper($m[1]) . $m[2] : null;
                // بدون كود صالح أو مكرر: بيضل على القديم، وبياخد كود تلقائي أول ما تنحط فئته ويتعدّل
                if (!$code || isset($used[$code])) { $kept[$p->property_code] = $p->trial_property_code; continue; }
                $used[$code] = true;
                DB::table('properties')->where('id', $p->id)->update(['legacy_property_code' => $p->property_code, 'property_code' => $code]);
            }
            Log::info('property codes switched', ['switched' => count($rows) - count($kept), 'kept_old' => $kept]);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('properties', 'legacy_property_code')) return;

        DB::transaction(function () {
            // العقارات اللي انضافت بعد التبديل ما إلها كود قديم: بتاخد الرقم التالي من الترقيم القديم
            $n = DB::table('properties')->pluck('property_code')->merge(DB::table('properties')->pluck('legacy_property_code'))
                ->map(fn($c) => preg_match('/^RE-\d{4}-(\d+)$/', (string) $c, $m) ? (int) $m[1] : 0)->max();
            foreach (DB::table('properties')->where('property_code', 'not like', 'RE-%')->orderBy('id')->get(['id', 'property_code', 'legacy_property_code', 'created_at']) as $p) {
                $old = $p->legacy_property_code ?: 'RE-' . substr((string) $p->created_at, 0, 4) . '-' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT);
                DB::table('properties')->where('id', $p->id)->update(['property_code' => $old, 'trial_property_code' => $p->property_code, 'legacy_property_code' => null]);
            }
        });
        Schema::table('properties', function (Blueprint $t) {
            $t->dropIndex(['legacy_property_code']);
            $t->dropColumn('legacy_property_code');
        });
    }
};
