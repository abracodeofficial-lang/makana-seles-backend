<?php

namespace App\Http\Controllers\API;

use App\Models\{Employee, NotificationLog, Owner, OwnerUpdate, Property};
use App\Support\{PriceCategories, PublishState};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// لوحتي (الملاك): الموظف بيشوف الملاك المحددين إله بس (sales_employee_owners_id)، والمدير بيختار أي موظف أو الكل
class OwnerBoardController extends BaseController
{
    private function isManager(Employee $user): bool
    {
        return $user->managesOwnersBoard();
    }

    // فريق أوبريشن الملاك — منفصل عن أوبريشن المهتمين
    private function members()
    {
        return Employee::active()->where('is_owners_operation', true)->orderBy('full_name')->get(['id', 'full_name']);
    }

    // GET /api/owner-board/team — لفلتر وقوائم صفحة الملاك واللوحة
    public function team(Request $request): JsonResponse
    {
        abort_unless($request->user()->canSeeOwners() || $request->user()->canSeeOwnersBoard(), 403);
        $data = ['members' => $this->members()];
        if ($this->isManager($request->user())) {
            $data['candidates'] = Employee::active()->where('is_owners_operation', false)->orderBy('full_name')->get(['id', 'full_name', 'job_title']);
        }
        return $this->success($data);
    }

    // POST /api/owner-board/team { employee_id }
    public function addMember(Request $request): JsonResponse
    {
        abort_unless($this->isManager($request->user()), 403, 'الفريق بيحدده المدير بس');
        $request->validate(['employee_id' => 'required|integer'], ['employee_id.required' => 'اختار الموظف']);
        $e = Employee::active()->findOrFail($request->employee_id);
        $e->forceFill(['is_owners_operation' => true])->save();
        return $this->success(null, "انضاف {$e->short_name} لأوبريشن الملاك");
    }

    // DELETE /api/owner-board/team/{id} — ملاكه بيضلوا محددين إله لحد ما ينتقلوا لغيره
    public function removeMember(Request $request, int $id): JsonResponse
    {
        abort_unless($this->isManager($request->user()), 403, 'الفريق بيحدده المدير بس');
        $e = Employee::findOrFail($id);
        $e->forceFill(['is_owners_operation' => false])->save();
        $left = Owner::where('sales_employee_owners_id', $id)->count();
        return $this->success(['owners' => $left], "انشال {$e->short_name} من أوبريشن الملاك" . ($left ? " — لسا {$left} مالك باسمه، حددلهم موظف تاني" : ''));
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
            'code'                => $p->property_code,
            'property_type_id'    => $p->property_type_id,
            'property_type'       => $p->propertyType?->name,
            'direction'           => $p->direction,
            'marketing_type_id'   => $p->marketing_type_id,
            'location_category'   => $p->location_category,
            'price'               => (float) $p->listed_price,
            'price_label'         => PriceCategories::forProperty($p),
            'status'              => $p->status,
            'marketing_agreement' => $p->marketing_agreement ?: null,
            'accepted'            => $p->workflow_status === PublishState::PUBLISHED, // وافق عليها المدير بصفحة النشر
        ];
    }

    private const PROPERTY_COLUMNS = ['id', 'owner_id', 'name', 'property_code', 'property_type_id', 'direction', 'marketing_type_id', 'location_category',
        'listed_price', 'price_category', 'total_area', 'status', 'marketing_agreement', 'workflow_status'];

    // GET /api/owner-board?employee_id= (للمدير: فاضي = الكل، none = بدون موظف)
    public function index(Request $request): JsonResponse
    {
        $manager = $this->isManager($request->user());
        $who     = $manager ? $request->query('employee_id') : $request->user()->id;

        $owners = Owner::query()
            // بدون موظف = فاضي أو محدد لحدا مش من أوبريشن الملاك
            ->when($who === 'none', fn($q) => $q->where(fn($w) => $w->whereNull('sales_employee_owners_id')
                ->orWhereNotIn('sales_employee_owners_id', $this->members()->pluck('id'))))
            ->when($who && $who !== 'none', fn($q) => $q->where('sales_employee_owners_id', $who))
            ->with(['salesEmployeeOwners:id,full_name', 'propertyType:id,name', 'neighborhood:id,name',
                'properties' => fn($q) => $q->select([...self::PROPERTY_COLUMNS, 'neighborhood_id'])->with(['propertyType:id,name', 'neighborhood:id,name'])])
            ->latest()->latest('id')->get();

        // آخر تواصل لكل مالك
        $lastIds = OwnerUpdate::selectRaw('max(id) as id')->groupBy('owner_id')->pluck('id');
        $last    = OwnerUpdate::whereIn('id', $lastIds)->with('employee:id,full_name')->get()->keyBy('owner_id');

        $rows = $owners->map(function (Owner $o) use ($last) {
            $u = $last[$o->id] ?? null;
            $f = $o->follow_up_date?->toDateString();
            $from = fn(callable $get) => $o->properties->map($get)->filter()->unique()->take(2)->implode('، ') ?: null;
            return [
                // للعرض: من المالك نفسه، والفاضي من عقاراته المضافة
                'facts' => [
                    'property_type'  => $o->propertyType?->name ?? $from(fn($p) => $p->propertyType?->name),
                    'neighborhood'   => $o->neighborhood?->name ?? $from(fn($p) => $p->neighborhood?->name),
                    'price_category' => $o->price_category ?? $from(fn($p) => PriceCategories::forProperty($p)),
                ],
                'id'              => $o->id,
                'owner_code'      => $o->owner_code,
                'name'            => $o->name,
                'type'            => $o->type,
                'phone'           => $o->phone,
                'whatsapp'        => $o->whatsapp,
                'sale_stage'        => $o->sale_stage,
                'sale_stage_detail' => $o->sale_stage_detail,
                'request_status'    => $o->request_status,
                // للفلاتر: قيمة المالك، والفاضي بينأخذ من عقاراته
                'property_type_id'  => $o->property_type_id,
                'marketing_type_id' => $o->marketing_type_id,
                'location_category' => $o->location_category,
                'price_category'    => $o->price_category,
                'employee'        => $o->salesEmployeeOwners?->only(['id', 'full_name']),
                'follow_up_date'  => $f,
                'follow_up_state' => $this->followState($f),
                'last_update'     => $u ? ['body' => $u->body, 'channel' => $u->channel, 'by' => $u->employee?->short_name, 'at' => $u->created_at] : null,
                'properties'      => $o->properties->map(fn($p) => $this->propertyRow($p))->values(),
                'created_at'      => $o->created_at,
            ];
        });

        $employees = $manager ? $this->members() : [];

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

        return $this->success($o->only(['id', 'owner_code', 'name', 'type', 'phone', 'whatsapp', 'address', 'exclusive_status', 'group', 'notes', 'sale_stage', 'sale_stage_detail', 'request_status']) + [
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

    // PATCH /api/owner-board/{id}/journey — رحلة البيع وحالة الطلب للموظف على ملاكه
    public function journey(Request $request, int $id): JsonResponse
    {
        $owner = $this->findOwner($request, $id);
        $data  = $request->validate([
            'sale_stage'        => ['required_without:request_status', \Illuminate\Validation\Rule::in(array_keys(Owner::STAGES))],
            'sale_stage_detail' => ['nullable', \Illuminate\Validation\Rule::in(array_merge(...array_values(Owner::STAGES)))],
            'request_status'    => ['required_without:sale_stage', \Illuminate\Validation\Rule::in(Owner::STATUSES)],
        ]);
        $owner->update($data);
        return $this->success(null, 'تم الحفظ');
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
            'employee_id' => ['required', \Illuminate\Validation\Rule::exists('employees', 'id')->whereNull('deleted_at')->where('is_owners_operation', 1)],
        ], ['owner_ids.required' => 'ما في ملاك محددين', 'employee_id.required' => 'اختار الموظف', 'employee_id.exists' => 'الموظف مش من أوبريشن الملاك']);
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
