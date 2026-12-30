<?php

namespace App\Services;

use App\Models\{Lead, LeadRequest, LeadRequestUpdate, Visit};

// منطق طلبات المهتم: سجل الأحداث التلقائية + مزامنة ملخص المهتم (اللي بيعتمد عليه الجدول والفلاتر)
class LeadRequestService
{
    // حدث تلقائي بالسجل (تسليم، تغيير مرحلة، نقل مسؤول، إغلاق...) باسم اللي عمله
    public static function log(LeadRequest $r, string $body, ?int $by = null): LeadRequestUpdate
    {
        return $r->updates()->create([
            'employee_id' => $by ?? auth()->id(),
            'type'        => 'system',
            'body'        => $body,
        ]);
    }

    // درجة الاهتمام بتتبع مرحلة الرحلة تلقائياً. إذا للمهتم أكتر من طلب مفتوح: المرحلة الأبعد هي اللي بتحدد.
    // بتشتغل عند نقل المرحلة بس، فالدرجات القديمة بتضل زي ما هي. بترجّع اسم الدرجة إذا تغيّرت
    public static function followStage(LeadRequest $r): ?string
    {
        $lead   = Lead::findOrFail($r->lead_id);
        $order  = array_flip(Lead::SPECIALIST_STAGES);
        $stages = $lead->requests()->where('request_status', '!=', 'مغلق')->whereKeyNot($r->id)->pluck('specialist_stage')->push($r->specialist_stage);
        $stage  = $stages->filter(fn($s) => isset($order[$s]))->sortByDesc(fn($s) => $order[$s])->first();
        $level  = $stage ? \App\Models\InterestLevel::named(Lead::STAGE_LEVELS[$stage]) : null;
        if (!$level || $level === $lead->update_status) return null;
        $lead->update(['update_status' => $level]);
        return $level;
    }

    // حجز الزيارة اكتمل: الطلب بينتقل لمرحلة الزيارة لحاله. لقدّام بس — اللي وصل أبعد ما بيرجع
    public static function visitBooked(Visit $visit): bool
    {
        if (!$visit->property_id || !$visit->bookingComplete()) return false;
        $r = LeadRequest::where('lead_id', $visit->lead_id)->where('property_id', $visit->property_id)
            ->where('request_status', '!=', 'مغلق')->latest('id')->first();
        if (!$r || !in_array($r->specialist_stage, [null, Lead::SPECIALIST_STAGES[0]], true)) return false;

        $r->update(['specialist_stage' => 'زيارة']);
        $level = self::followStage($r);
        self::log($r, 'اكتمل حجز الزيارة، والعميل انتقل لمرحلة الزيارة' . ($level ? " · درجة الاهتمام: {$level}" : ''));
        self::syncLead($r->lead()->first());
        return true;
    }

    // ملخص المهتم = من طلباته: مفتوح إذا في طلب مفتوح، أقرب متابعة، آخر تحديث، آخر أخصائي
    public static function syncLead(Lead $lead): void
    {
        $requests = $lead->requests()->get();
        if ($requests->isEmpty()) return;

        $open    = $requests->where('request_status', '!=', 'مغلق');
        $focus   = $open->sortByDesc('updated_at')->first() ?? $requests->sortByDesc('updated_at')->first();
        $handed  = ($open->isNotEmpty() ? $open : $requests)->whereNotNull('broker_employee_id')->sortByDesc('handed_over_at')->first();
        $lastNote = LeadRequestUpdate::whereIn('lead_request_id', $requests->pluck('id'))
            ->where('type', 'note')->latest()->latest('id')->first();

        $lead->forceFill([
            'request_status'            => $open->isNotEmpty() ? 'مفتوح' : 'مغلق',
            'follow_up_date'            => $open->pluck('follow_up_date')->filter()->min(),
            'operation_employee_id'     => $focus->operation_employee_id ?? $lead->operation_employee_id,
            'operation_status'          => $focus->operation_status,
            'broker_employee_id'        => $handed?->broker_employee_id,
            'specialist_stage'          => $handed?->specialist_stage,
            'agreed_amount'             => $handed?->agreed_amount,
            'assigned_to_specialist_at' => $handed?->handed_over_at,
            'update_notes'              => $lastNote?->body ?? $lead->update_notes,
            'update_date'               => $lastNote?->created_at?->toDateString() ?? $lead->update_date,
        ])->saveQuietly();
    }

    // كل عقار مربوط بالمهتم إله طلب — بينعمل تلقائي لما ينربط عقار جديد
    public static function ensureRequests(Lead $lead, ?int $by = null): void
    {
        $existing = $lead->requests()->withTrashed()->pluck('property_id')->all();
        $propertyIds = $lead->properties()->pluck('properties.id')->all();

        // مهتم بدون أي طلب → طلب عام بدون عقار
        if (!$propertyIds && !$existing) {
            self::create($lead, null, $by);
            return;
        }
        foreach (array_diff($propertyIds, $existing) as $pid) {
            // إذا في طلب عام بدون عقار وفاضي، نربطه بالعقار بدل ما نعمل طلب جديد
            $general = $lead->requests()->whereNull('property_id')->first();
            if ($general) { $general->update(['property_id' => $pid]); continue; }
            self::create($lead, $pid, $by);
        }
    }

    public static function create(Lead $lead, ?int $propertyId, ?int $by = null): LeadRequest
    {
        $r = $lead->requests()->create([
            'property_id'           => $propertyId,
            'operation_employee_id' => $lead->operation_employee_id,
            'request_status'        => 'مفتوح',
            'follow_up_date'        => $lead->follow_up_date,
            'created_by'            => $by ?? auth()->id(),
        ]);
        self::log($r, 'تم فتح الطلب', $by);
        return $r;
    }
}
