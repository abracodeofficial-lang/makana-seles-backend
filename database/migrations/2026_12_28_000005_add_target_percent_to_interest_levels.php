<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

// تارجت الدرجة: نسبتها المطلوبة من طلبات الموظف (بتلوّن بطاقتها بلوحتي أخضر/أحمر). الاهتمام الأولي بيبدأ على 10%
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('interest_levels', 'target_percent')) return;
        Schema::table('interest_levels', fn(Blueprint $t) => $t->unsignedTinyInteger('target_percent')->nullable());
        DB::table('interest_levels')->where('key', 'initial')->update(['target_percent' => 10]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('interest_levels', 'target_percent')) Schema::table('interest_levels', fn(Blueprint $t) => $t->dropColumn('target_percent'));
    }
};
