<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// "اقتراحات أخرى" انلغت من درجة الاهتمام، وكل اللي عليها صاروا "طلبات بحث" (حتى المحذوفين)
return new class extends Migration {
    public function up(): void
    {
        $ids = DB::table('leads')->where('update_status', 'اقتراحات أخرى')->pluck('id')->all();
        if (!$ids) return;
        // الأرقام بتنحفظ باللوج قبل التغيير، لو احتجنا نرجّعهم
        Log::info('update_status: اقتراحات أخرى → طلبات بحث', ['count' => count($ids), 'lead_ids' => $ids]);
        DB::table('leads')->where('update_status', 'اقتراحات أخرى')->update(['update_status' => 'طلبات بحث']);
    }

    public function down(): void {}
};
