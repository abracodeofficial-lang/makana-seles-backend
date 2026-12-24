<?php

namespace App\Http\Controllers\API;

use App\Models\{Employee, NotificationLog, OperationPropertyTypeAssignment, Owner, OwnerUpdate, Property};
use App\Support\{PriceCategories, PublishState};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// لوحتي (الملاك): الموظف بيشوف الملاك المحددين إله بس (sales_employee_owners_id)، والمدير بيختار أي موظف أو الكل
class OwnerBoardController extends BaseController
{
    private function isManager(Employee $user): bool
    {
        return $user->isAdmin() || ($user->hasPermission('leads', 'approve') && $user->hasPermission('owners', 'view'));
    }

    private function findOwner(Request $request, int $id): Owner
    {
        $owner = Owner::findOrFail($id);
        abort_unless((int) $owner->sales_employee_owners_id === (int) $request->user()->id || $this->isManager($request->user()),
            403, 'هاد المالك مش محدد إلك');
        return $owner;
    }

    private function followState(?string $date): ?string
    {
        $today = now(config('app.business_timezone'))->toDateString();
        return !$date ? null : ($date === $today ? 'اليوم' : ($date < $today ? 'متأخر' : 'قادم'));
    }

    private function propertyRow(Property $p): array
    {
        return [
            'id'                  => $p->id,
            'name'                => $p->name,
            'code'                => $p->trial_property_code ?: $p->property_code,
            'property_type_id'    => $p->property_type_id,
            'property_type'       => $p->propertyType?->name,
            'direction'           => $p->direction,
            'price'               => (float) $p->listed_price,
            'price_label'         => PriceCategories::forPrice((float) $p->listed_price),
            'status'              => $p->status,
            'marketing_agreement' => $p->marketing_agreement ?: null,
            'accepted'            => $p->workflow_status === PublishState::PUBLISHED, // وافق عليها المدير بصفحة النشر
        ];
    }

    private const PROPERTY_COLUMNS = ['id', 'owner_id', 'name', 'property_code', 'trial_property_code', 'property_type_id', 'direction',
        'listed_price', 'status', 'marketing_agreement', 'workflow_status'];

    // GET /api/owner-board?employee_id= (للمدير: فاضي = الكل، none = بدون موظف)
    public function index(Request $request): JsonResponse
    {
        $manager = $this->isManager($request->user());
        $who     = $manager ? $request->query('employee_id') : $request->user()->id;

        $owners = Owner::query()
            ->when($who === 'none', fn($q) => $q->whereNull('sales_employee_owners_id'))
            ->when($who && $who !== 'none', fn($q) => $q->where('sales_employee_owners_id', $who))
            ->with(['salesEmployeeOwners:id,full_name',
                'properties' => fn($q) => $q->select(self::PROPERTY_COLUMNS)->with('propertyType:id,name')])
            ->latest()->latest('id')->get();

        // آخر تواصل لكل مالك
        $lastIds = OwnerUpdate::selectRaw('max(id) as id')->groupBy('owner_id')->pluck('id');
        $last    = OwnerUpdate::whereIn('id', $lastIds)->with('employee:id,full_name')->get()->keyBy('owner_id');

        $rows = $owners->map(function (Owner $o) use ($last) {
            $u = $last[$o->id] ?? null;
            $f = $o->follow_up_date?->toDateString();
            return [
                'id'              => $o->id,
                'owner_code'      => $o->owner_code,
                'name'            => $o->name,
                'type'            => $o->type,
                'phone'           => $o->phone,
                'whatsapp'        => $o->whatsapp,
                'employee'        => $o->salesEmployeeOwners?->only(['id', 'full_name']),
                'follow_up_date'  => $f,
                'follow_up_state' => $this->followState($f),
                'last_update'     => $u ? ['body' => $u->body, 'channel' => $u->channel, 'by' => $u->employee?->short_name, 'at' => $u->created_at] : null,
                'properties'      => $o->properties->map(fn($p) => $this->propertyRow($p))->values(),
                'created_at'      => $o->created_at,
            ];
        });

        $employees = [];
        if ($manager) {
            $ids = OperationPropertyTypeAssignment::pluck('employee_id')
                ->merge(Owner::whereNotNull('sales_employee_owners_id')->distinct()->pluck('sales_employee_owners_id'))->unique();
            $employees = Employee::whereIn('id', $ids)->orderBy('full_name')->get(['id', 'full_name']);
        }

        return response()->json([
            'status'     => true,
            'manager'    => $manager,
            'can_assign' => $manager && $request->user()->can('owners.edit'),
            'employees'  => $employees,
            'data'       => $rows,
        ]);
    }

    // GET /api/owner-board/{id} — بيانات المالك وعقاراته وسجل التواصل
    public function show(Request $request, int $id): JsonResponse
    {
        $o = $this->findOwner($request, $id)->load(['city:id,name', 'salesEmployeeOwners:id,full_name',
            'properties' => fn($q) => $q->select(self::PROPERTY_COLUMNS)->with('propertyType:id,name')]);
        $f = $o->follow_up_date?->toDateString();

        return $this->success($o->only(['id', 'owner_code', 'name', 'type', 'phone', 'whatsapp', 'address', 'exclusive_status', 'group', 'notes']) + [
            'city'            => $o->city?->name,
            'employee'        => $o->salesEmployeeOwners?->only(['id', 'full_name']),
            'follow_up_date'  => $f,
            'follow_up_state' => $this->followState($f),
            'properties'      => $o->properties->map(fn($p) => $this->propertyRow($p))->values(),
            'updates'         => $o->updates()->with('employee:id,full_name')->get()->map(fn($u) => [
                'id' => $u->id, 'channel' => $u->channel, 'body' => $u->body, 'by' => $u->employee?->short_name,
                'next_follow_up_date' => $u->next_follow_up_date?->toDateString(), 'created_at' => $u->created_at,
            ]),
        ]);
    }

    // POST /api/owner-board/{id}/updates — تسجيل تواصل + موعد المتابعة الجاية (فاضي = ما في متابعة)
    public function addUpdate(Request $request, int $id): JsonResponse
    {
        $owner = $this->findOwner($request, $id);
        $data  = $request->validate([
            'body'                => 'required|string|max:5000',
            'channel'             => 'required|in:' . implode(',', OwnerUpdate::CHANNELS),
            'next_follow_up_date' => 'nullable|date_format:Y-m-d',
        ], ['body.required' => 'اكتب التحديث', 'channel.required' => 'اختار قناة التواصل']);

        DB::transaction(function () use ($owner, $data, $request) {
            $owner->updates()->create($data + ['employee_id' => $request->user()->id]);
            $owner->follow_up_date = $data['next_follow_up_date'] ?? null;
            $owner->save();
        });
        return $this->success(null, 'تم حفظ التحديث');
    }

    // POST /api/owner-board/assign { owner_ids, employee_id } — توزيع الملاك على موظفي الأوبريشن
    public function assign(Request $request): JsonResponse
    {
        abort_unless($this->isManager($request->user()), 403, 'التوزيع للمدير بس');
        $data = $request->validate([
            'owner_ids'   => 'required|array|min:1|max:5000',
            'owner_ids.*' => 'integer',
            'employee_id' => ['required', \Illuminate\Validation\Rule::exists('employees', 'id')->whereNull('deleted_at')],
        ], ['owner_ids.required' => 'ما في ملاك محددين', 'employee_id.required' => 'اختار الموظف']);
        $to = (int) $data['employee_id'];

        // موديل موديل حتى التغيير يتسجل بسجل العمليات
        $moved = DB::transaction(function () use ($data, $to) {
            $rows = Owner::whereIn('id', $data['owner_ids'])
                ->where(fn($q) => $q->whereNull('sales_employee_owners_id')->orWhere('sales_employee_owners_id', '!=', $to))->get();
            foreach ($rows as $o) $o->update(['sales_employee_owners_id' => $to]);
            return $rows->count();
        });
        if (!$moved) return $this->error('كل هدول الملاك محددين لنفس الموظف أصلاً', 422);

        $name = Employee::find($to)->short_name;
        try {
            NotificationLog::send($to, 'تحددلك ملاك جدد', "صار عندك {$moved} مالك جديد للمتابعة — شوفهم بلوحة الملاك.", 'معلومة', '/my-owners');
        } catch (\Throwable $e) { report($e); } // الإشعار تكميلي
        return $this->success(['moved' => $moved], "تم تحديد {$moved} مالك لـ {$name}");
    }
}
