<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// فئة الموقع (نص) — حقل جديد بمعلومات العقار
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'location_category')) {
            Schema::table('properties', fn(Blueprint $t) => $t->string('location_category', 100)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('properties', 'location_category')) {
            Schema::table('properties', fn(Blueprint $t) => $t->dropColumn('location_category'));
        }
    }
};
