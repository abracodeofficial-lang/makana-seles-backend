<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// عقار هولد: كوده وتاريخ إضافته بينكتبوا بالإيد
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'is_hold')) Schema::table('properties', fn(Blueprint $t) => $t->boolean('is_hold')->default(false)->index());
    }

    public function down(): void
    {
        if (Schema::hasColumn('properties', 'is_hold')) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn('is_hold'));
    }
};
