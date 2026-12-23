<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// مسودات العقارات — بجدول لحالها حتى ما تدخل بالأعداد والفلاتر والربط مع المهتمين
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('property_drafts')) return;
        Schema::create('property_drafts', function (Blueprint $t) {
            $t->id();
            $t->json('data');
            $t->unsignedBigInteger('created_by')->nullable()->index();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_drafts');
    }
};
