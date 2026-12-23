<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "هل العقار يعتبر فرصة؟" بقسم المميزات — فاضي = ما تحدد
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'is_opportunity')) {
            Schema::table('properties', fn(Blueprint $t) => $t->boolean('is_opportunity')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('properties', 'is_opportunity')) {
            Schema::table('properties', fn(Blueprint $t) => $t->dropColumn('is_opportunity'));
        }
    }
};
