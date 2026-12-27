<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// حجز الزيارة صار بالتاريخ بس — الوقت بيضل للزيارات القديمة (إعادة التشغيل ما بتغيّر شي)
return new class extends Migration {
    public function up(): void
    {
        // ->change() بيحتاج doctrine/dbal ومش منزّلة
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) DB::statement('ALTER TABLE visits MODIFY visit_time TIME NULL');
    }

    // في زيارات بدون وقت، فما منرجّعه إجباري
    public function down(): void {}
};
