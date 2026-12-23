<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// قسم التسويق: اللوحة، متابعة النشر على المنصات، روابط المحتوى، وصورة الكفر والبوستر
return new class extends Migration {
    public function up(): void
    {
        $columns = [
            'sign_suitable'   => fn(Blueprint $t) => $t->boolean('sign_suitable')->nullable(),
            'sign_status'     => fn(Blueprint $t) => $t->string('sign_status', 50)->nullable(),
            'published_site'  => fn(Blueprint $t) => $t->boolean('published_site')->nullable(),
            'published_aqar'  => fn(Blueprint $t) => $t->boolean('published_aqar')->nullable(),
            'published_bayut' => fn(Blueprint $t) => $t->boolean('published_bayut')->nullable(),
            'designs_url'     => fn(Blueprint $t) => $t->string('designs_url', 500)->nullable(),
            'brochure_url'    => fn(Blueprint $t) => $t->string('brochure_url', 500)->nullable(),
            'tiktok_url'      => fn(Blueprint $t) => $t->string('tiktok_url', 500)->nullable(),
        ];
        foreach ($columns as $name => $add) {
            if (!Schema::hasColumn('properties', $name)) Schema::table('properties', $add);
        }
        if (Schema::hasTable('property_images') && !Schema::hasColumn('property_images', 'kind')) {
            Schema::table('property_images', fn(Blueprint $t) => $t->string('kind', 20)->nullable()); // cover / poster / فاضي = صورة عادية
        }
    }

    public function down(): void
    {
        foreach (['sign_suitable', 'sign_status', 'published_site', 'published_aqar', 'published_bayut', 'designs_url', 'brochure_url', 'tiktok_url'] as $name) {
            if (Schema::hasColumn('properties', $name)) Schema::table('properties', fn(Blueprint $t) => $t->dropColumn($name));
        }
        if (Schema::hasColumn('property_images', 'kind')) Schema::table('property_images', fn(Blueprint $t) => $t->dropColumn('kind'));
    }
};
