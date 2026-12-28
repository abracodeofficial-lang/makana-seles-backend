<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// المهتمين: "تاريخ الإضافة التجريبي" انتقل لتاريخ الإضافة، ومن هلق تاريخ الإضافة تلقائي.
// التاريخ الأصلي محفوظ بـ legacy_created_at، والتجريبي بيضل زي ما هو بدون استخدام. down() بيرجّع الأصلي.
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('leads', 'legacy_created_at')) {
            Schema::table('leads', fn(Blueprint $t) => $t->dateTime('legacy_created_at')->nullable());
        }

        DB::transaction(function () {
            $moved = 0;
            foreach (DB::table('leads')->whereNull('legacy_created_at')->whereNotNull('trial_added_date')->orderBy('id')->get(['id', 'trial_added_date', 'created_at']) as $l) {
                $date = substr((string) $l->trial_added_date, 0, 10);
                if (!$l->created_at || Carbon::parse($l->created_at)->setTimezone(config('app.business_timezone'))->toDateString() === $date) continue;
                // 9:00 UTC = 12:00 الظهر بالرياض: نفس اليوم بالتوقيتين
                DB::table('leads')->where('id', $l->id)->update(['legacy_created_at' => $l->created_at, 'created_at' => $date . ' 09:00:00']);
                $moved++;
            }
            Log::info('leads trial_added_date moved to created_at', ['moved' => $moved]);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('leads', 'legacy_created_at')) return;
        DB::table('leads')->whereNotNull('legacy_created_at')->update(['created_at' => DB::raw('legacy_created_at')]);
        Schema::table('leads', fn(Blueprint $t) => $t->dropColumn('legacy_created_at'));
    }
};
