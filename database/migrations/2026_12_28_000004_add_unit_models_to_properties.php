<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// الأدوار: نماذج الوحدات (JSON) والضمانات (كل ضمان بسطر)
return new class extends Migration {
    public function up(): void
    {
        foreach (['unit_models', 'warranties'] as $c) {
            if (!Schema::hasColumn('properties', $c)) Schema::table('properties', fn(Blueprint $t) => $t->text($c)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['unit_models', 'warranties'] as $c) {
            if (Schema::hasColumn('properties', $c)) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn($c));
        }
    }
};
