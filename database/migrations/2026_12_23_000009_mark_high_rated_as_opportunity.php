<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// العقارات المقيّمة 4.3 وأعلى قبل هالقاعدة بتصير فرصة (بعدها الموديل بيعملها تلقائياً)
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('properties', 'is_opportunity') || !Schema::hasColumn('properties', 'rating_overall')) return;
        DB::table('properties')->where('rating_overall', '>=', 4.3)->update(['is_opportunity' => true]);
    }

    public function down(): void {}
};
