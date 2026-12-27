<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// حقول العمارة اللي بيحتاجها توليد الوصف
return new class extends Migration {
    private const COLUMNS = ['street_width_2', 'kitchen_type', 'electricity_meters', 'payment_methods', 'available_documents'];

    public function up(): void
    {
        $add = array_values(array_filter(self::COLUMNS, fn($c) => !Schema::hasColumn('properties', $c)));
        if (!$add) return;
        Schema::table('properties', function (Blueprint $t) use ($add) {
            foreach ($add as $c) match ($c) {
                'street_width_2'     => $t->decimal($c, 6, 2)->nullable(),
                'electricity_meters' => $t->unsignedSmallInteger($c)->nullable(),
                'kitchen_type'       => $t->string($c, 30)->nullable(),
                default              => $t->string($c, 255)->nullable(),
            };
        });
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $c) {
            if (Schema::hasColumn('properties', $c)) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn($c));
        }
    }
};
