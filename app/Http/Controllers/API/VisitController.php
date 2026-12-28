<?php

namespace App\Http\Controllers\API;

use App\Models\{Visit, Lead, NotificationLog, Property};
use App\Services\LeadRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VisitController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $query = Visit::with([
            'lead:id,name,phone,lead_code',
            'property:id,name,property_code',
            'assignedEmployee:id,full_name',
        ]);

        $mine = fn($q) => $request->user()->ownLeadsOnly()
            ? $q->where(fn($w) => $w->where('assigned_employee_id', $request->user()->id)->orWhereHas('lead', fn($l) => $l->visibleTo($request->user())))
            : $q;
        $mine($query);

        if ($request->date)        $query->whereDate('visit_date', $request->date);
        if ($request->status)      $query->where('status', $request->status);
        if ($request->employee_id) $query->where('assigned_employee_id', $request->employee_id);
        if ($request->lead_id)     $query->where('lead_id', $request->lead_id);

        // الحالية والقادمة بس: من اليوم وطالع، بدون الملغية والمنتهية، والأقرب أول
        $upcoming = $request->boolean('upcoming');
        if ($upcoming) {
            $query->whereDate('visit_date', '>=', now(config('app.business_timezone'))->toDateString())
                ->whereNotIn('status', Visit::CLOSED)
                ->orderBy('visit_date')->orderBy('visit_time');
        } else {
            $query->latest('visit_date');
        }

        $stats = [
            'total'     => $mine(Visit::query())->count(),
            'today'     => $mine(Visit::query())->whereDate('visit_date', today())->count(),
            'confirmed' => $mine(Visit::query())->where('status','مؤكدة')->count(),
            'done'      => $mine(Visit::query())->where('status','تمت')->count(),
        ];

        return response()->json(['status'=>true,'stats'=>$stats,'data'=>$query->paginate($upcoming ? 100 : 15)->toArray()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lead_id'              => 'required|exists:leads,id',
            'name'                 => 'required|string|max:255',
            'property_id'          => 'required_without:location|nullable|exists:properties,id',
            'location'             => 'nullable|string|max:255',
            'detailed_address'     => 'nullable|string',
            'visit_date'           => 'required|date|after_or_equal:today',
            'visit_time'           => 'nullable|date_format:H:i',
            'assigned_employee_id' => 'nullable|exists:employees,id',
            'notes'                => 'nullable|string',
        ], [
            'name.required'             => 'اكتب اسم العميل قبل حجز الزيارة',
            'visit_time.date_format'    => 'وقت الزيارة مش صحيح',
            'property_id.required_without' => 'الطلب مش مربوط بعقار، اربطه بعقار أول',
            'visit_date.required'       => 'حدد التاريخ المتوقع للزيارة',
            'visit_date.after_or_equal' => 'تاريخ الزيارة لازم يكون اليوم أو بعده',
        ]);

        $name = trim($data['name']);
        unset($data['name']);
        $property = !empty($data['property_id']) ? Property::find($data['property_id']) : null;
        $code = $property ? $property->property_code : null;
        if ($property && empty($data['location'])) $data['location'] = "{$property->name} — {$code}";
        $visit = Visit::create($data);

        // مهتم بدون اسم: الاسم اللي انكتب بالحجز بينحفظ بملفه، والاسم الموجود ما بيتغير
        $lead = Lead::find($data['lead_id']);
        if (blank($lead->name)) $lead->update(['name' => $name]);

        // الحجز بيبين بسجل الطلب المشترك بين الأوبريشن والأخصائي
        $req = $property ? $lead->requests()->where('property_id', $property->id)->first() : null;
        if ($req) LeadRequestService::log($req, "حجز زيارة للعقار {$code} بتاريخ {$visit->when}");

        Lead::where('id', $data['lead_id'])->update([
            'visit_date'        => $data['visit_date'],
            'visit_coordinated' => true,
            'visit_status'      => 'مجدولة',
        ]);

        if (!empty($data['assigned_employee_id'])) {
            NotificationLog::send(
                $data['assigned_employee_id'],
                'موعد زيارة جديد',
                "لديك موعد زيارة بتاريخ {$data['visit_date']}" . (!empty($data['visit_time']) ? " الساعة {$data['visit_time']}" : ''),
                'تحذير',
                "/my-requests"
            );
        }

        return $this->success($visit->load(['lead','property','assignedEmployee']), 'تم حجز الزيارة بنجاح', 201);
    }

    public function confirm(int $id): JsonResponse
    {
        $visit = Visit::findOrFail($id);
        $visit->update(['status' => 'مؤكدة']);
        Lead::where('id', $visit->lead_id)->update(['visit_status' => 'مؤكدة']);
        NotificationLog::send(
            $visit->assigned_employee_id ?? auth()->id(),
            'تم تأكيد الزيارة',
            "تم تأكيد موعد الزيارة للعقار {$visit->property?->name}",
            'نجاح'
        );
        return $this->success($visit->fresh(), 'تم تأكيد الزيارة');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $visit = Visit::findOrFail($id);
        $visit->update(['status' => 'ملغية', 'notes' => $request->reason]);
        Lead::where('id', $visit->lead_id)->update(['visit_status' => 'ملغية']);
        return $this->success(null, 'تم إلغاء الزيارة');
    }
}
