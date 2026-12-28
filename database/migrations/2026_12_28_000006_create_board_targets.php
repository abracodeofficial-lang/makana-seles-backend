<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

// تارجت كل بطاقة بلوحتي بمكان واحد (بدل ما يكون على درجة الاهتمام)
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('board_targets')) {
            Schema::create('board_targets', function (Blueprint $t) {
                $t->id();
                $t->string('key', 20)->unique();
                $t->decimal('percent', 4, 1)->nullable();
                $t->timestamps();
            });
        }
        $old = Schema::hasColumn('interest_levels', 'target_percent');
        // الاهتمام الأولي بيضل على الرقم المحفوظ (حتى لو انمسح)، والباقي الأرقام المطلوبة
        $initial = $old && ($l = DB::table('interest_levels')->where('key', 'initial')->first()) ? $l->target_percent : 10;
        foreach (['open' => 35, 'initial' => $initial, 'search' => 8, 'handed' => 60, 'sold' => 1] as $key => $percent) {
            DB::table('board_targets')->insertOrIgnore(['key' => $key, 'percent' => $percent, 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($old) Schema::table('interest_levels', fn(Blueprint $t) => $t->dropColumn('target_percent'));
    }

    public function down(): void
    {
        Schema::dropIfExists('board_targets');
    }
};
