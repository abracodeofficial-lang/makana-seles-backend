<?php

namespace App\Http\Controllers\API;

use App\Models\{LeaveRequest, NotificationLog};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveRequestController extends BaseController
{
    // الموافقة/الرفض/الاستفسار: بس الأدمن أو اللي عنده صلاحية "اعتماد" على الإجازات
    private function denyUnlessApprover(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if ($user->isAdmin() || $user->hasPermission('leave_requests', 'approve')) return null;
        return $this->error('ما عندك صلاحية اعتماد الإجازات', 403);
    }

    // GET /api/leave-requests/export?from=&to= — كل الطلبات اللي بتتقاطع مع الفترة، بدون تقسيم صفحات
    public function export(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date', 'to' => 'required|date']);

        $query = LeaveRequest::with(['employee:id,full_name,employee_number', 'leaveType:id,name'])
            ->whereDate('from_date', '<=', $data['to'])
            ->whereDate('to_date', '>=', $data['from']);

        if (!$request->user()->hasPermission('leave_requests', 'approve')) {
            $query->where('employee_id', $request->user()->id);
        }

        return $this->success($query->orderBy('from_date')->get());
    }

    public function index(Request $request): JsonResponse
    {
        $user  = $request->user();
        $query = LeaveRequest::with(['employee:id,full_name,employee_number','leaveType:id,name']);

        if (!$user->isAdmin() && !$user->hasPermission('leave_requests','approve')) {
            $query->where('employee_id', $user->id);
        }

        if ($request->status)        $query->where('final_status', $request->status);
        if ($request->employee_id)   $query->where('employee_id', $request->employee_id);
        if ($request->leave_type_id) $query->where('leave_type_id', $request->leave_type_id);

        $stats = [
            'total'    => $query->clone()->count(),
            'pending'  => $query->clone()->where('final_status','قيد المراجعة')->count(),
            'approved' => $query->clone()->where('final_status','معتمدة')->count(),
            'rejected' => $query->clone()->where('final_status','مرفوضة')->count(),
        ];

        return response()->json(['status'=>true,'stats'=>$stats,'data'=>$query->latest()->paginate(15)->toArray()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        // HR/المدراء بيقدروا يقدّموا عن موظف تاني (مثلاً إجازة مرضية فاتت)
        $onBehalf = $request->filled('employee_id') && (int) $request->employee_id !== $user->id;
        if ($onBehalf && !$user->isAdmin() && !$user->hasPermission('leave_requests', 'approve')) {
            return $this->error('ما عندك صلاحية تقدّم إجازة عن موظف تاني', 403);
        }

        $type   = \App\Models\LeaveType::find($request->leave_type_id);
        $isSick = $type && str_contains($type->name, 'مرض');
        // الإجازة المرضية بتنقدّم بعد ما تصير (لحد 30 يوم لورا)، والتقديم بالنيابة لحد 60 يوم
        $earliest = $onBehalf ? today()->subDays(60) : ($isSick ? today()->subDays(30) : today());

        $data = $request->validate([
            'employee_id'   => 'nullable|exists:employees,id',
            'leave_type_id' => 'required|exists:leave_types,id',
            'from_date'     => 'required|date|after_or_equal:' . $earliest->toDateString(),
            'to_date'       => 'required|date|after_or_equal:from_date',
            'reason'        => 'required|string',
            'attachment'    => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ], [
            'from_date.after_or_equal' => $earliest->isToday()
                ? 'تاريخ البداية لازم يكون اليوم أو بعده'
                : 'تاريخ البداية قديم كتير (أقدم تاريخ مسموح ' . $earliest->toDateString() . ')',
        ]);
        unset($data['employee_id']);

        $employee = $onBehalf ? \App\Models\Employee::findOrFail($request->employee_id) : $user;
        $balance  = $employee->getLeaveBalance($data['leave_type_id']);
        $days     = LeaveRequest::calcDays($data['from_date'], $data['to_date']);

        if ($balance && $balance->total_days !== 999 && $balance->remaining_days < $days) {
            return $this->error("الرصيد غير كافٍ، متبقي {$balance->remaining_days} يوم فقط", 422);
        }

        if ($request->hasFile('attachment')) {
            $data['attachment_path'] = $request->file('attachment')
                ->store("leave-requests/{$employee->id}", 'public');
        }

        $data['employee_id'] = $employee->id;
        $req = LeaveRequest::create($data);

        $typeName = $type?->name ?? 'إجازة';
        NotificationLog::sendToApprovers('leave_requests', "طلب {$typeName} جديد",
            $onBehalf
                ? "قدّم {$user->full_name} عن {$employee->full_name} طلب {$typeName} من {$data['from_date']} إلى {$data['to_date']} — بانتظار الموافقة"
                : "قدم {$employee->full_name} طلب {$typeName} من {$data['from_date']} إلى {$data['to_date']}",
            'معلومة', '/leaves');
        if ($onBehalf) {
            NotificationLog::send($employee->id, "تم تقديم {$typeName} عنك",
                "قدّم {$user->full_name} عنك طلب {$typeName} من {$data['from_date']} إلى {$data['to_date']}", 'معلومة', '/leaves');
        }

        return $this->success($req->load('leaveType'), 'تم إرسال طلب الإجازة بنجاح', 201);
    }

    public function managerApprove(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessApprover($request)) return $deny;
        $request->validate(['notes' => 'nullable|string']);
        $req = LeaveRequest::whereIn('manager_status', ['قيد الانتظار', 'إرجاع'])->find($id);
        if (!$req) return $this->error('لا يمكن الموافقة على هذا الطلب بحالته الحالية', 422);
        $req->approveByManager($request->user()->id, $request->notes);
        NotificationLog::send($req->employee_id, 'موافقة المدير على إجازتك', 'وافق المدير على طلب إجازتك وهو الآن قيد مراجعة HR', 'معلومة');
        NotificationLog::sendToApprovers('leave_requests', 'طلب إجازة بانتظار اعتماد HR',
            "وافق المدير على طلب إجازة {$req->employee->full_name} — بانتظار اعتماد الموارد البشرية",
            'معلومة', '/leaves');
        return $this->success(null, 'تمت الموافقة وإحالتها لـ HR');
    }

    public function managerReject(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessApprover($request)) return $deny;
        $request->validate(['notes' => 'required|string']);
        $req = LeaveRequest::findOrFail($id);
        $req->rejectByManager($request->user()->id, $request->notes);
        NotificationLog::send($req->employee_id, 'رفض طلب الإجازة', "تم رفض طلب إجازتك: {$request->notes}", 'تحذير');
        return $this->success(null, 'تم رفض الطلب');
    }

    public function managerInquire(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessApprover($request)) return $deny;
        $request->validate(['notes' => 'required|string']);
        $req = LeaveRequest::findOrFail($id);
        $req->returnByManager($request->user()->id, $request->notes);
        NotificationLog::send($req->employee_id, 'استفسار على طلب إجازتك',
            "طلب المدير توضيحاً بخصوص طلب إجازتك: {$request->notes}", 'تحذير', '/leaves');
        return $this->success(null, 'تم إرسال الاستفسار للموظف');
    }

    public function hrApprove(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessApprover($request)) return $deny;
        $request->validate(['notes' => 'nullable|string']);
        $req = LeaveRequest::where('manager_status','موافق')
            ->whereIn('hr_status', ['قيد الانتظار', 'إرجاع'])->find($id);
        if (!$req) return $this->error('لا يمكن الاعتماد على هذا الطلب بحالته الحالية', 422);
        $req->approveByHR($request->user()->id, $request->notes);
        NotificationLog::send($req->employee_id, 'اعتماد إجازتك',
            "تم اعتماد إجازتك من {$req->from_date->format('Y-m-d')} إلى {$req->to_date->format('Y-m-d')}", 'نجاح');
        return $this->success(null, 'تم اعتماد الإجازة وتحديث الحضور والرصيد تلقائياً');
    }

    public function hrReject(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessApprover($request)) return $deny;
        $request->validate(['notes' => 'required|string']);
        $req = LeaveRequest::findOrFail($id);
        $req->rejectByHR($request->user()->id, $request->notes);
        NotificationLog::send($req->employee_id, 'رفض طلب الإجازة من HR', "رفض قسم HR طلب إجازتك: {$request->notes}", 'تحذير');
        return $this->success(null, 'تم رفض الطلب');
    }

    public function hrInquire(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessApprover($request)) return $deny;
        $request->validate(['notes' => 'required|string']);
        $req = LeaveRequest::findOrFail($id);
        $req->returnByHR($request->user()->id, $request->notes);
        NotificationLog::send($req->employee_id, 'استفسار على طلب إجازتك',
            "طلب قسم الموارد البشرية توضيحاً بخصوص طلب إجازتك: {$request->notes}", 'تحذير', '/leaves');
        return $this->success(null, 'تم إرسال الاستفسار للموظف');
    }

    // رد الموظف على استفسار المدير/HR على نفس الطلب (بدون تقديم طلب جديد)
    public function clarify(Request $request, int $id): JsonResponse
    {
        $request->validate(['clarification' => 'required|string']);

        $req = LeaveRequest::where('employee_id', $request->user()->id)->findOrFail($id);

        if ($req->manager_status !== 'إرجاع' && $req->hr_status !== 'إرجاع') {
            return $this->error('هذا الطلب لا ينتظر توضيحاً حالياً', 422);
        }

        $req->clarify($request->clarification);

        NotificationLog::sendToApprovers('leave_requests', 'رد الموظف على الاستفسار',
            "رد {$req->employee->full_name} على استفساركم بخصوص طلب الإجازة {$req->request_number}: {$request->clarification}",
            'معلومة', '/leaves');

        return $this->success($req->fresh(), 'تم إرسال التوضيح، الطلب أصبح قيد المراجعة مجدداً');
    }
}
