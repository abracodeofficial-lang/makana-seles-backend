<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};

// درجة "حجز" صارت مربوطة بمرحلة الحجز بالرحلة، فلازم تضل معروفة لو تغيّر اسمها من الإعدادات
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('interest_levels') || DB::table('interest_levels')->where('key', 'booked')->exists()) return;
        DB::table('interest_levels')->where('name', 'حجز')->whereNull('key')->update(['key' => 'booked']);
    }

    public function down(): void
    {
        DB::table('interest_levels')->where('key', 'booked')->update(['key' => null]);
    }
};
