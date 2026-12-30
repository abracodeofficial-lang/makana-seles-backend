<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// عقار قديم انضاف من فورم المهتم بكوده القديم: الكود ما بيمشي على القاعدة وما بيتبدّل لحاله
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'manual_code')) Schema::table('properties', fn(Blueprint $t) => $t->boolean('manual_code')->default(false));
    }

    public function down(): void
    {
        if (Schema::hasColumn('properties', 'manual_code')) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn('manual_code'));
    }
};
