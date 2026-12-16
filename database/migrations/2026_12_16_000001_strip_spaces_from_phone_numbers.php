<?php

use App\Support\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// بيشيل المسافات من أرقام جوال المهتمين والملاك المحفوظة — آمن للتكرار (بيمرّ بس على الأرقام اللي فيها مسافات)
// مباشرة على الجدول بدون أحداث الموديل، فما بيعبّي سجل العمليات ولا بيغيّر updated_at
return new class extends Migration
{
    public function up(): void
    {
        foreach (['leads' => ['phone'], 'owners' => ['phone', 'whatsapp']] as $table => $cols) {
            if (!Schema::hasTable($table)) continue;
            foreach ($cols as $col) {
                if (!Schema::hasColumn($table, $col)) continue;
                DB::table($table)->select('id', $col)->whereNotNull($col)->orderBy('id')
                    ->chunkById(500, function ($rows) use ($table, $col) {
                        foreach ($rows as $row) {
                            $clean = Phone::strip($row->{$col});
                            if ($clean !== $row->{$col}) DB::table($table)->where('id', $row->id)->update([$col => $clean]);
                        }
                    });
            }
        }
    }

    public function down(): void
    {
        // ما في رجوع: المسافات كانت تنسيق بس
    }
};
