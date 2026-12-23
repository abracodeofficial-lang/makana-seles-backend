<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// تقييم العقار من 5: الموقع والمواصفات والسعر، والعام معدّلهم (بينحسب بالموديل)
return new class extends Migration {
    private const COLUMNS = ['rating_location', 'rating_specs', 'rating_price', 'rating_overall'];

    public function up(): void
    {
        foreach (self::COLUMNS as $name) {
            if (!Schema::hasColumn('properties', $name)) {
                Schema::table('properties', fn(Blueprint $t) => $t->decimal($name, 2, 1)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $name) {
            if (Schema::hasColumn('properties', $name)) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn($name));
        }
    }
};
