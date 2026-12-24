<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

// لوحتي للملاك: سجل تواصل ومتابعة لكل مالك + صلاحية الصفحة
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('owners', 'follow_up_date')) {
            Schema::table('owners', fn(Blueprint $t) => $t->date('follow_up_date')->nullable());
        }

        if (!Schema::hasTable('owner_updates')) {
            Schema::create('owner_updates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_id')->constrained('owners')->cascadeOnDelete();
                $table->unsignedBigInteger('employee_id')->nullable();
                $table->string('channel', 30);
                $table->text('body');
                $table->date('next_follow_up_date')->nullable();
                $table->timestamps();
                $table->index(['owner_id', 'created_at']);
            });
        }

        // كل مجموعة بتشوف "لوحتي" أو "الملاك" بتشوف لوحة الملاك (كل موظف بيشوف الملاك المحددين إله بس)
        $cols = ['can_view', 'can_add', 'can_edit', 'can_delete', 'can_export', 'can_approve'];
        foreach (DB::table('permission_groups')->get(['id', 'name']) as $g) {
            $rows = fn() => DB::table('permission_group_pages')->where('permission_group_id', $g->id);
            if ($rows()->where('page_key', 'owners_board')->exists()) continue;

            $admin = $g->name === 'مدير النظام'
                || $rows()->where('page_key', 'roles')->where('can_view', 1)->where('can_edit', 1)->where('can_delete', 1)->exists();
            $had = $rows()->whereIn('page_key', ['my_board', 'owners'])->where('can_view', 1)->exists();

            DB::table('permission_group_pages')->insert([
                'permission_group_id' => $g->id, 'page_key' => 'owners_board', 'page_name' => 'لوحتي (الملاك)',
                'created_at' => now(), 'updated_at' => now(),
            ] + array_fill_keys($cols, $admin || $had ? 1 : 0));
        }
    }

    public function down(): void
    {
        DB::table('permission_group_pages')->where('page_key', 'owners_board')->delete();
        Schema::dropIfExists('owner_updates');
        if (Schema::hasColumn('owners', 'follow_up_date')) Schema::table('owners', fn(Blueprint $t) => $t->dropColumn('follow_up_date'));
    }
};
