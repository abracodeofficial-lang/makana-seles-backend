<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// تكملة تبديل الأكواد: اللي كوده التجريبي مش على القاعدة بيظهر زي ما انكتب بدل RE-2026-xxx.
// أول ما تنحط فئته ويتعدّل بياخد كود تلقائي. الرجوع من down() تبع 2026_12_28_000001.
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'legacy_property_code')) return;

        DB::transaction(function () {
            $used = DB::table('properties')->pluck('property_code')->mapWithKeys(fn($c) => [mb_strtolower($c) => true])->all();
            $done = [];
            $rows = DB::table('properties')->whereNull('legacy_property_code')->where('property_code', 'like', 'RE-%')->whereNull('deleted_at')
                ->orderBy('id')->get(['id', 'property_code', 'trial_property_code']);
            foreach ($rows as $p) {
                $code = trim((string) $p->trial_property_code);
                if ($code === '' || isset($used[mb_strtolower($code)])) continue;
                $used[mb_strtolower($code)] = true;
                $done[$p->property_code] = $code;
                DB::table('properties')->where('id', $p->id)->update(['legacy_property_code' => $p->property_code, 'property_code' => $code]);
            }
            Log::info('remaining trial codes shown', $done);
        });
    }

    public function down(): void {}
};
