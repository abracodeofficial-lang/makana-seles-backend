<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

// حقول العقد والترخيص بتاب "معلومات المالك"
return new class extends Migration {
    public function up(): void
    {
        $columns = [
            'marketing_agreement'       => fn(Blueprint $t) => $t->string('marketing_agreement', 30)->nullable(), // عقد وساطة / اتفاق مرن
            'deed_number'               => fn(Blueprint $t) => $t->string('deed_number', 100)->nullable(),        // رقم السجل العقاري أو الصك
            'brokerage_contract_number' => fn(Blueprint $t) => $t->string('brokerage_contract_number', 100)->nullable(),
            'brokerage_contract_expiry' => fn(Blueprint $t) => $t->date('brokerage_contract_expiry')->nullable(),
            'ad_license_url'            => fn(Blueprint $t) => $t->text('ad_license_url')->nullable(),
            'commission_included'       => fn(Blueprint $t) => $t->boolean('commission_included')->nullable(),    // العمولة ضمن سعر البيع
        ];
        foreach ($columns as $name => $add) {
            if (!Schema::hasColumn('properties', $name)) Schema::table('properties', $add);
        }

        // اللي كان معلّم "تم عقد وساطة"
        DB::table('properties')->where('has_brokerage_contract', true)->whereNull('marketing_agreement')
            ->update(['marketing_agreement' => 'عقد وساطة']);
    }

    public function down(): void
    {
        foreach (['marketing_agreement', 'deed_number', 'brokerage_contract_number', 'brokerage_contract_expiry', 'ad_license_url', 'commission_included'] as $name) {
            if (Schema::hasColumn('properties', $name)) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn($name));
        }
    }
};
