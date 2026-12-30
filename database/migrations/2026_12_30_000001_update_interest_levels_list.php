<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};

// القائمة المعتمدة: استفسار ← اهتمام أولي ← اهتمام عالي ← حجز ← تم البيع.
// "طلب بحث" بتنخفى من الاختيار بس: المهتمين اللي عليها بيضلوا عليها. ما بنلمس جدول المهتمين
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('interest_levels')) return;
        DB::transaction(function () {
            DB::table('interest_levels')->insertOrIgnore(['name' => 'حجز', 'color' => 'purple', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('interest_levels')->where('name', 'حجز')->update(['is_active' => true]);
            DB::table('interest_levels')->where('key', 'search')->update(['is_active' => false]);

            $id    = fn(string $col, string $v) => DB::table('interest_levels')->where($col, $v)->value('id');
            $first = array_filter([$id('key', 'inquiry'), $id('key', 'initial'), $id('key', 'high'), $id('name', 'حجز'), $id('key', 'sold')]);
            $rest  = DB::table('interest_levels')->whereNotIn('id', $first)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
            foreach ([...$first, ...$rest] as $i => $x) DB::table('interest_levels')->where('id', $x)->update(['sort_order' => $i + 1]);
        });
    }

    public function down(): void
    {
        DB::table('interest_levels')->where('key', 'search')->update(['is_active' => true]);
    }
};
