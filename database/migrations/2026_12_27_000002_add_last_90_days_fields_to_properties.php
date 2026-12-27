<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// تاب "معلومات المالك": صفقة ببسيطة وعدد التراخيص آخر 90 يوم
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'has_deal_90d')) Schema::table('properties', fn(Blueprint $t) => $t->boolean('has_deal_90d')->nullable());
        if (!Schema::hasColumn('properties', 'licenses_90d')) Schema::table('properties', fn(Blueprint $t) => $t->unsignedTinyInteger('licenses_90d')->nullable()); // 0 إلى 3
    }

    public function down(): void
    {
        foreach (['has_deal_90d', 'licenses_90d'] as $name) {
            if (Schema::hasColumn('properties', $name)) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn($name));
        }
    }
};
