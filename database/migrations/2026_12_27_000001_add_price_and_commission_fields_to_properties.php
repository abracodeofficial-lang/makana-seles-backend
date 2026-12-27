<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// تاب "معلومات المالك": مبلغ عمولة مكانة وتاريخ تحديث السعر
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'commission_amount')) Schema::table('properties', fn(Blueprint $t) => $t->decimal('commission_amount', 15, 2)->nullable());
        if (!Schema::hasColumn('properties', 'price_update_date')) Schema::table('properties', fn(Blueprint $t) => $t->date('price_update_date')->nullable());
    }

    public function down(): void
    {
        foreach (['commission_amount', 'price_update_date'] as $name) {
            if (Schema::hasColumn('properties', $name)) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn($name));
        }
    }
};
