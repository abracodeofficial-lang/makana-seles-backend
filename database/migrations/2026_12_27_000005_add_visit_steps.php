<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// خطوات الزيارة: حجز ← تأكيد ← إرسال الحجز ← إرسال اللوكيشن ← تمت أو لم تتم (ومين حددها)
return new class extends Migration {
    public function up(): void
    {
        foreach (['booking_sent_at', 'location_sent_at', 'result_at'] as $c) {
            if (!Schema::hasColumn('visits', $c)) Schema::table('visits', fn(Blueprint $t) => $t->timestamp($c)->nullable());
        }
        if (!Schema::hasColumn('visits', 'result_by_id')) {
            Schema::table('visits', fn(Blueprint $t) => $t->foreignId('result_by_id')->nullable()->constrained('employees')->nullOnDelete());
        }
        // ->change() بيحتاج doctrine/dbal ومش منزّلة. الحالة الجديدة بآخر القائمة، فالقيم القديمة ما بتتأثر
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE visits MODIFY status ENUM('مجدولة','مؤكدة','تمت','ملغية','لم تتم') NOT NULL DEFAULT 'مجدولة'");
            DB::statement("ALTER TABLE leads MODIFY visit_status ENUM('مجدولة','مؤكدة','تمت','ملغية','لم تتم') NULL");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('visits', 'result_by_id')) Schema::table('visits', fn(Blueprint $t) => $t->dropConstrainedForeignId('result_by_id'));
        foreach (['booking_sent_at', 'location_sent_at', 'result_at'] as $c) {
            if (Schema::hasColumn('visits', $c)) Schema::table('visits', fn(Blueprint $t) => $t->dropColumn($c));
        }
    }
};
