<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// لما المدير ينقل الطلب لأوبريشن تاني، شغل الأول بيضل محسوب إله: مين استقبل الطلب، مين سلّمه، مين سكّره.
// فاضي = الأوبريشن الحالي نفسه
return new class extends Migration
{
    private const COLS = ['credit_new_op', 'credit_handed_op', 'credit_closed_op'];

    public function up(): void
    {
        foreach (self::COLS as $c) {
            if (!Schema::hasColumn('lead_requests', $c)) Schema::table('lead_requests', fn(Blueprint $t) => $t->unsignedBigInteger($c)->nullable()->index());
        }
    }

    public function down(): void
    {
        foreach (self::COLS as $c) {
            if (Schema::hasColumn('lead_requests', $c)) Schema::table('lead_requests', fn(Blueprint $t) => $t->dropColumn($c));
        }
    }
};
