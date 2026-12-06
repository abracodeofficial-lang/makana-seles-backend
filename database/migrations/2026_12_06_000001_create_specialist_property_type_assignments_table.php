<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // تخصيص الأخصائيين لأنواع العقارات — نفس فكرة تخصيص الأوبريشن، بيتدار من الإعدادات
        if (!Schema::hasTable('specialist_property_type_assignments')) {
            Schema::create('specialist_property_type_assignments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->foreignId('property_type_id')->constrained('property_types')->cascadeOnDelete();
                $table->timestamps();
                $table->softDeletes();
                $table->unsignedBigInteger('deleted_by')->nullable();
                $table->unique(['employee_id', 'property_type_id'], 'spec_pt_assign_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('specialist_property_type_assignments');
    }
};
