<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// درجات الاهتمام صارت من الإعدادات. key: درجات النظام بيعتمد عليها (البيع، بطاقات لوحتي)، وبتضل شغالة لو تغيّر اسمها
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('interest_levels')) {
            Schema::create('interest_levels', function (Blueprint $t) {
                $t->id();
                $t->string('key', 20)->nullable()->unique();
                $t->string('name', 100)->unique();
                $t->string('color', 20)->default('gray');
                $t->unsignedSmallInteger('sort_order')->default(0);
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }
        if (!DB::table('interest_levels')->exists()) {
            foreach ([['sold', 'تم البيع', 'green'], ['inquiry', 'استفسار', 'blue'], ['search', 'طلبات بحث', 'purple'], ['initial', 'اهتمام أولي', 'amber'], ['high', 'اهتمام عالي', 'teal']] as $i => [$key, $name, $color]) {
                DB::table('interest_levels')->insert(compact('key', 'name', 'color') + ['sort_order' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        // كانت enum بقيم ثابتة. القيم الحالية بتضل زي ما هي
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) DB::statement('ALTER TABLE leads MODIFY update_status VARCHAR(100) NULL');
    }

    // العمود بيضل نص: ممكن يكون فيه درجات جديدة ما بتقبلها القائمة القديمة
    public function down(): void { Schema::dropIfExists('interest_levels'); }
};
