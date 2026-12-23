<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// "قيد المراجعة" ما عادت من حالات العقار (المراجعة صارت بتصنيف النشر) — القديمة بتصير محجوز
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('properties')) return;
        DB::table('properties')->where('status', 'قيد المراجعة')->update(['status' => 'محجوز']);
    }

    public function down(): void {}
};
