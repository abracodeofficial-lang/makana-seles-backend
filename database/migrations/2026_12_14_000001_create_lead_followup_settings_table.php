<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // أتمتة متابعة الطلبات: ملخص صباحي لكل موظف + تنبيه المدير بالطلبات المتأخرة (سطر واحد)
    public function up(): void
    {
        if (Schema::hasTable('lead_followup_settings')) return;

        Schema::create('lead_followup_settings', function (Blueprint $t) {
            $t->id();
            $t->boolean('digest_enabled')->default(false);     // ملخص صباحي لكل موظف بمتابعاته
            $t->boolean('alert_enabled')->default(false);      // تنبيه المدير بالمتأخر
            $t->string('send_time', 5)->default('09:00');      // وقت الإرسال (أيام العمل بس)
            $t->unsignedSmallInteger('overdue_days')->default(3); // متأخر أكتر من كم يوم ليوصل للمدير
            $t->date('last_digest_on')->nullable();
            $t->date('last_alert_on')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_followup_settings');
    }
};
