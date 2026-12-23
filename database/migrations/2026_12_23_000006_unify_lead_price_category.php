<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// فئة السعر الوسطى عند المهتمين كانت مكتوبة "بين 4-10M" وعند العقارات "بين 4M-10M" — صاروا نفس الاسم.
// العمود كان enum، فبيصير نص والقيم المسموحة بيفحصها الكود (App\Support\PriceCategories)
return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $type = DB::selectOne(
                'SELECT DATA_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['leads', 'price_category']
            )?->t;
            if ($type === 'enum') DB::statement('ALTER TABLE `leads` MODIFY `price_category` VARCHAR(50) NULL');
        }
        DB::table('leads')->where('price_category', 'بين 4-10M')->update(['price_category' => 'بين 4M-10M']);
    }

    public function down(): void
    {
        DB::table('leads')->where('price_category', 'بين 4M-10M')->update(['price_category' => 'بين 4-10M']);
    }
};
