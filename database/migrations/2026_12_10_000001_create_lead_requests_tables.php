<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // الطلب = مهتم × عقار. كل طلب إله حالته ومرحلته ومسؤوليه وسجل تحديثاته
        if (!Schema::hasTable('lead_requests')) {
            Schema::create('lead_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
                $table->foreignId('property_id')->nullable()->constrained('properties')->nullOnDelete();
                $table->foreignId('operation_employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->foreignId('broker_employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->string('operation_status')->nullable();
                $table->string('specialist_stage')->nullable();
                $table->decimal('agreed_amount', 14, 2)->nullable();
                $table->string('request_status')->default('مفتوح');
                $table->date('follow_up_date')->nullable();
                $table->timestamp('handed_over_at')->nullable();
                $table->unsignedBigInteger('handed_over_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->unsignedBigInteger('deleted_by')->nullable();
                $table->index(['lead_id', 'request_status']);
            });
        }

        // سجل التحديثات — كل سطر بيحمل كاتبه ووقته؛ type=note كتابة موظف، type=system حدث تلقائي
        if (!Schema::hasTable('lead_request_updates')) {
            Schema::create('lead_request_updates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lead_request_id')->constrained('lead_requests')->cascadeOnDelete();
                $table->unsignedBigInteger('employee_id')->nullable();
                $table->string('type', 20)->default('note');
                $table->string('channel', 30)->nullable();
                $table->text('body');
                $table->date('next_follow_up_date')->nullable();
                $table->unsignedBigInteger('edited_by')->nullable();
                $table->timestamp('edited_at')->nullable();
                $table->timestamps();
                $table->index(['lead_request_id', 'created_at']);
            });
        }

        // النسخ السابقة لأي تحديث انعدّل — حتى ما يضيع حق الكاتب الأصلي
        if (!Schema::hasTable('lead_request_update_revisions')) {
            Schema::create('lead_request_update_revisions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lead_request_update_id')->constrained('lead_request_updates')->cascadeOnDelete();
                $table->text('body');
                $table->string('channel', 30)->nullable();
                $table->date('next_follow_up_date')->nullable();
                $table->unsignedBigInteger('edited_by')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        $this->backfill();
    }

    // كل مهتم موجود بيصير إله طلب لكل عقار مربوط فيه (أو طلب واحد بدون عقار)،
    // و"تحديث حالة الطلب" القديم بيصير أول تحديث بالسجل
    private function backfill(): void
    {
        if (DB::table('lead_requests')->exists()) return;

        DB::table('leads')->whereNull('deleted_at')->orderBy('id')->chunkById(200, function ($leads) {
            foreach ($leads as $lead) {
                $propertyIds = DB::table('lead_property')->where('lead_id', $lead->id)->orderBy('id')->pluck('property_id')->all() ?: [null];
                $closed = $lead->request_status === 'مغلق';

                foreach ($propertyIds as $i => $pid) {
                    $rid = DB::table('lead_requests')->insertGetId([
                        'lead_id'               => $lead->id,
                        'property_id'           => $pid,
                        'operation_employee_id' => $lead->operation_employee_id,
                        'broker_employee_id'    => $lead->broker_employee_id,
                        'operation_status'      => $lead->operation_status,
                        'specialist_stage'      => $lead->specialist_stage,
                        'agreed_amount'         => $lead->agreed_amount,
                        'request_status'        => $closed ? 'مغلق' : 'مفتوح',
                        'follow_up_date'        => $closed ? null : $lead->follow_up_date,
                        'handed_over_at'        => $lead->assigned_to_specialist_at,
                        'closed_at'             => $closed ? $lead->updated_at : null,
                        'created_by'            => $lead->created_by,
                        'created_at'            => $lead->created_at,
                        'updated_at'            => $lead->updated_at,
                    ]);

                    if ($i === 0 && trim((string) $lead->update_notes) !== '') {
                        $at = $lead->update_date ? $lead->update_date . ' 12:00:00' : $lead->updated_at;
                        DB::table('lead_request_updates')->insert([
                            'lead_request_id' => $rid,
                            'employee_id'     => $lead->operation_employee_id ?: $lead->created_by,
                            'type'            => 'note',
                            'channel'         => 'سابق',
                            'body'            => trim($lead->update_notes),
                            'created_at'      => $at,
                            'updated_at'      => $at,
                        ]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_request_update_revisions');
        Schema::dropIfExists('lead_request_updates');
        Schema::dropIfExists('lead_requests');
    }
};
