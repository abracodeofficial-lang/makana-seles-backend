<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// قسم المالية بالعقار: بيانات الحجز اللي بتطلع منها استمارة الحجز
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('property_bookings')) return;
        Schema::create('property_bookings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id')->index();
            $t->unsignedBigInteger('lead_id')->index();
            $t->date('booking_date');
            $t->decimal('booking_amount', 15, 2);
            $t->string('buyer_id_number', 20)->nullable();
            $t->decimal('initial_sale_price', 15, 2)->nullable();
            $t->string('payment_method', 50)->nullable();
            $t->string('id_image_path')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void { Schema::dropIfExists('property_bookings'); }
};
