<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// قواعد رصيد الإجازات: احتساب بالتناسب لأول سنة + نوع بينخصم من رصيد نوع تاني
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            if (!Schema::hasColumn('leave_types', 'prorate')) {
                $table->boolean('prorate')->default(false)->after('total_days');
            }
            if (!Schema::hasColumn('leave_types', 'deduct_from_type_id')) {
                $table->unsignedBigInteger('deduct_from_type_id')->nullable()->after('prorate');
            }
        });

        // السنوية: 21 يوم وبتنحسب بالتناسب للي تعاقد خلال السنة
        DB::table('leave_types')->where('name', 'like', '%سنوية%')->update(['total_days' => 21, 'prorate' => true]);
    }

    public function down(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            if (Schema::hasColumn('leave_types', 'deduct_from_type_id')) $table->dropColumn('deduct_from_type_id');
            if (Schema::hasColumn('leave_types', 'prorate')) $table->dropColumn('prorate');
        });
    }
};
