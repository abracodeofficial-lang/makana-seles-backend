<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

// المالك صار طلب معلن: بيانات عقاره المبدئية + رحلة البيع (تواصل ← موافقة ← إضافة) + حالة الطلب
return new class extends Migration
{
    private const COLUMNS = [
        'property_type_id' => 'unsignedBigInteger', 'marketing_type_id' => 'unsignedBigInteger', 'neighborhood_id' => 'unsignedBigInteger',
        'sales_specialist_id' => 'unsignedBigInteger', 'location_category' => 'string', 'price_category' => 'string',
        'map_url' => 'text', 'ad_url' => 'text', 'ad_source' => 'string', 'sale_stage_detail' => 'string',
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $type) {
            if (!Schema::hasColumn('owners', $name)) Schema::table('owners', fn(Blueprint $t) => $t->{$type}($name)->nullable());
        }
        if (!Schema::hasColumn('owners', 'area')) Schema::table('owners', fn(Blueprint $t) => $t->decimal('area', 12, 2)->nullable());
        if (!Schema::hasColumn('owners', 'request_status')) Schema::table('owners', fn(Blueprint $t) => $t->string('request_status', 20)->default('مفتوح')->index());
        if (Schema::hasColumn('owners', 'sale_stage')) return;

        Schema::table('owners', fn(Blueprint $t) => $t->string('sale_stage', 30)->default('تواصل')->index());
        // اللي عنده عقار بالنظام وصل أصلاً لمرحلة الإضافة، ونوع التسويق من آخر عقار محدد عليه
        $owners = DB::table('properties')->whereNotNull('owner_id')->whereNull('deleted_at')->orderBy('id')->get(['owner_id', 'marketing_agreement'])->groupBy('owner_id');
        foreach ($owners as $id => $props) {
            DB::table('owners')->where('id', $id)->update([
                'sale_stage'        => 'إضافة',
                'sale_stage_detail' => $props->pluck('marketing_agreement')->filter()->last(),
            ]);
        }
    }

    public function down(): void
    {
        foreach ([...array_keys(self::COLUMNS), 'area', 'request_status', 'sale_stage'] as $c) {
            if (Schema::hasColumn('owners', $c)) Schema::table('owners', fn(Blueprint $t) => $t->dropColumn($c));
        }
    }
};
