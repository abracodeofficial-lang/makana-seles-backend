<?php

namespace App\Http\Controllers\API;

use App\Models\{Owner, NotificationLog};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OwnerController extends BaseController
{
    private const OWNER_TYPES = ['مالك', 'وكيل', 'وسيط', 'مكتب', 'مطور', 'مشروع'];

    private const RELATIONS = ['city', 'neighborhood:id,name', 'propertyType:id,name', 'marketingType:id,name',
        'salesSpecialist:id,full_name', 'salesEmployeeOwners:id,full_name', 'salesEmployeeLeads:id,full_name'];

    // حقول طلب المعلن (نفسها بالإضافة والتعديل)
    private function requestRules(): array
    {
        return [
            'property_type_id'    => 'nullable|exists:property_types,id',
            'marketing_type_id'   => 'nullable|exists:marketing_types,id',
            'neighborhood_id'     => 'nullable|exists:neighborhoods,id',
            'sales_specialist_id' => 'nullable|exists:employees,id',
            'location_category'   => ['nullable', Rule::in(\App\Support\Directions::ALLOWED)],
            'price_category'      => ['nullable', Rule::in(\App\Support\PriceCategories::labels())],
            'area'                => 'nullable|numeric|min:0|max:999999999',
            'map_url'             => 'nullable|url:http,https|max:2000',
            'ad_url'              => 'nullable|url:http,https|max:2000',
            'ad_source'           => 'nullable|string|max:100',
            'sale_stage'          => ['sometimes', Rule::in(array_keys(Owner::STAGES))],
            'sale_stage_detail'   => ['nullable', Rule::in(array_merge(...array_values(Owner::STAGES)))],
            'request_status'      => ['sometimes', Rule::in(Owner::STATUSES)],
        ];
    }

    // كل حقول فورم المالك إلزامية ما عدا الاسم والملاحظات. ومش مطلوبة بالإضافة السريعة من فورم العقار (quick)
    private const REQUIRED = [
        'property_type_id' => 'نوع العقار', 'area' => 'المساحة', 'city_id' => 'المدينة', 'neighborhood_id' => 'الحي',
        'map_url' => 'لوكيشن', 'ad_url' => 'رابط الإعلان', 'ad_source' => 'مصدر الإعلان', 'marketing_type_id' => 'فئة العقار',
        'location_category' => 'فئة الموقع', 'price_category' => 'فئة السعر',
    ];

    private function assertComplete(Request $request, ?Owner $owner = null): void
    {
        // بالتعديل: الممنوع تفضية حقل معبّى، والقديم الناقص بيضل يتعدّل من الجدول
        $missing = array_filter(self::REQUIRED, fn($label, $key) => blank($request->input($key))
            && (!$owner || ($request->exists($key) && filled($owner->$key))), ARRAY_FILTER_USE_BOTH);
        // مدينة ما إلها أحياء بالنظام
        if (isset($missing['neighborhood_id']) && $request->filled('city_id')
            && !\DB::table('neighborhoods')->where('city_id', $request->input('city_id'))->exists()) unset($missing['neighborhood_id']);
        if ($missing) {
            throw \Illuminate\Validation\ValidationException::withMessages(array_map(fn($label) => ["$label مطلوب"], $missing));
        }
    }

    // كود المالك بيتولّد من آخر 4 أرقام بالواتساب، وإذا ما انكتب بيكون نفس رقم التواصل
    private const MESSAGES = [
        'phone.required'    => 'رقم التواصل مطلوب',
        'phone.regex'       => 'رقم التواصل لازم يكون فيه 4 أرقام على الأقل',
        'type.required'     => 'اختار صفة المعلن',
        'area.numeric'      => 'المساحة لازم تكون رقم',
        'map_url.url'       => 'رابط اللوكيشن مش صحيح',
        'ad_url.url'        => 'رابط الإعلان مش صحيح',
        'whatsapp.regex'    => 'رقم الواتساب لازم يكون فيه 4 أرقام على الأقل',
        'whatsapp.max'      => 'رقم الواتساب طويل',
    ];

    public function applyFilters($query, Request $request)
    {
        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                  ->orWhere('owner_code', 'like', "%{$request->search}%")
                  ->orWhere('phone', 'like', '%' . \App\Support\Phone::strip($request->search) . '%');
            });
        }
        if ($request->type)             $query->where('type', $request->type);
        if ($request->group)            $query->where('group', $request->group);
        if ($request->exclusive_status) $query->where('exclusive_status', $request->exclusive_status);
        if ($request->city_id)          $query->where('city_id', $request->city_id);
        if ($request->date_from)        $query->whereDate('created_at', '>=', $request->date_from);
        if ($request->date_to)          $query->whereDate('created_at', '<=', $request->date_to);
        if ($request->name)             $query->where('name', 'like', "%{$request->name}%");
        if ($request->price_update_from) $query->whereDate('price_update_date', '>=', $request->price_update_from);
        if ($request->price_update_to)   $query->whereDate('price_update_date', '<=', $request->price_update_to);
        if ($request->sales_employee_owners_id) $query->where('sales_employee_owners_id', $request->sales_employee_owners_id);
        // قيمة المالك نفسه، وإذا فاضية بناخدها من عقاراته
        foreach (['property_type_id', 'marketing_type_id', 'location_category'] as $col) {
            if ($v = $request->input($col)) $query->where(fn($q) => $q->where($col, $v)
                ->orWhere(fn($w) => $w->whereNull($col)->whereHas('properties', fn($p) => $p->where($col, $v))));
        }
        if ($request->phone) {
            $phone = \App\Support\Phone::strip($request->phone);
            $query->where(fn($q) => $q->where('phone', 'like', "%{$phone}%")->orWhere('whatsapp', 'like', "%{$phone}%"));
        }
        if ($request->request_status)   $query->where('request_status', $request->request_status);
        if ($request->stage)            $query->atStage($request->stage);
        if ($request->direction)        $query->whereHas('properties', fn($p) => $p->where('direction', $request->direction));
        if ($request->price_min)        $query->whereHas('properties', fn($p) => $p->where('listed_price', '>=', $request->price_min));
        if ($request->price_max)        $query->whereHas('properties', fn($p) => $p->where('listed_price', '<=', $request->price_max));
        if ($label = \App\Support\PriceCategories::LABELS[$request->price_range] ?? null) {
            $query->where(fn($q) => $q->where('price_category', $label)
                ->orWhere(fn($w) => $w->whereNull('price_category')->whereHas('properties', fn($p) => \App\Support\PriceCategories::apply($p, $request->price_range))));
        }

        return $query;
    }

    // GET /api/owners
    public function index(Request $request): JsonResponse
    {
        $query = $this->applyFilters(Owner::with($this->factRelations())->withCount('properties'), $request);

        // أرقام الداش بورد بتتبع الفلاتر المطبّقة، وكل قسم بيتجاهل فلتره الخاص
        $base = fn(?string $key = null) => $this->applyFilters(Owner::query(), new Request($request->except(['page', $key])));

        $stages = $base('stage')->selectRaw('sale_stage, sale_stage_detail, count(*) as n')->groupBy('sale_stage', 'sale_stage_detail')->get();
        $count  = fn(string $stage, ?string $detail = null) => (int) $stages->where('sale_stage', $stage)
            ->when($detail, fn($c) => $c->where('sale_stage_detail', $detail === 'none' ? null : $detail))->sum('n');
        $details = fn(string $stage) => collect(Owner::STAGES[$stage])
            ->map(fn($d) => ['value' => "{$stage}:{$d}", 'label' => $d, 'count' => $count($stage, $d)]);
        $statuses = $base('request_status')->selectRaw('request_status, count(*) as n')->groupBy('request_status')->pluck('n', 'request_status');

        $page = $query->latest()->paginate(15);
        $page->getCollection()->each(fn(Owner $o) => $this->withFacts($o));

        return response()->json([
            'status'      => true,
            'stats'       => ['total' => $base()->count()],
            'by_stage'    => collect(Owner::STAGES)->keys()->map(fn($s) => ['value' => $s, 'label' => $s, 'count' => $count($s)]),
            'by_approval' => $details('موافقة'),
            'by_added'    => $details('إضافة')->push(['value' => 'إضافة:none', 'label' => 'غير محدد', 'count' => $count('إضافة', 'none')]),
            'by_status'   => collect(Owner::STATUSES)->map(fn($s) => ['value' => $s, 'label' => $s, 'count' => (int) ($statuses[$s] ?? 0)]),
            'specialists' => \App\Models\Employee::active()->where(fn($q) => $q->where('is_specialist', true)
                ->orWhereIn('id', \App\Models\SpecialistPropertyTypeAssignment::select('employee_id')))->orderBy('full_name')->get(['id', 'full_name']),
            'data'        => $page->toArray(),
        ]);
    }

    private function factRelations(): array
    {
        return [...self::RELATIONS, 'properties' => fn($q) => $q->with(['propertyType:id,name', 'marketingType:id,name', 'city:id,name', 'neighborhood:id,name'])];
    }

    // بيانات العقار المعروضة: من المالك نفسه، والفاضي من عقاراته المضافة (أول قيمتين مختلفتين)
    private function withFacts(Owner $o): Owner
    {
        $from = fn(callable $get) => $o->properties->map($get)->filter()->unique()->take(2)->implode('، ') ?: null;
        $o->setAttribute('facts', [
            'property_type'     => $o->propertyType?->name ?? $from(fn($p) => $p->propertyType?->name),
            'marketing_type'    => $o->marketingType?->name ?? $from(fn($p) => $p->marketingType?->name),
            'area'              => $o->area ?? ($o->properties->count() === 1 ? ((float) $o->properties[0]->total_area ?: null) : null),
            'city'              => $o->city?->name ?? $from(fn($p) => $p->city?->name),
            'neighborhood'      => $o->neighborhood?->name ?? $from(fn($p) => $p->neighborhood?->name),
            'location_category' => $o->location_category ?? $from(fn($p) => $p->location_category),
            'price_category'    => $o->price_category ?? $from(fn($p) => \App\Support\PriceCategories::forProperty($p)),
            'map_url'           => $o->map_url ?? ($o->properties->count() === 1 ? $o->properties[0]->map_url : null),
        ]);
        return $o->unsetRelation('properties');
    }

    // GET /api/owners/export — كل السجلات المطابقة للفلاتر، بدون تقسيم صفحات
    public function export(Request $request): JsonResponse
    {
        $records = $this->applyFilters(
            Owner::with($this->factRelations())->withCount('properties'),
            $request
        )->latest()->get();

        return $this->success($records->map(fn(Owner $o) => $this->withFacts($o)));
    }

    // GET /api/owners/phone-check?phone=&except= — هل الرقم مسجّل من قبل (تنبيه وقت الكتابة)
    public function phoneCheck(Request $request): JsonResponse
    {
        $taken = Owner::withPhone($request->query('phone'), $request->integer('except') ?: null);
        return $this->success(['taken' => (bool) $taken, 'message' => $taken?->takenMessage()]);
    }

    // اللي شغله من لوحته بس ما بيعدّل وما بيحذف إلا ملاكه
    private function writable(int $id): Owner
    {
        $owner = Owner::findOrFail($id);
        $user  = auth()->user();
        abort_if($user->ownOwnersOnly() && (int) $owner->sales_employee_owners_id !== (int) $user->id, 403, 'هاد المالك مش محدد إلك');
        return $owner;
    }

    // GET /api/owners/{id}
    public function show(int $id): JsonResponse
    {
        $owner = Owner::with([...$this->factRelations(), 'createdBy:id,full_name'])->withCount('properties')->findOrFail($id);

        return $this->success($this->withFacts($owner));
    }

    // POST /api/owners
    // الأرقام العربية (٠٥٠…) → إنجليزية بالجوال والواتساب قبل الفحص والحفظ
    private function normalizeNumbers(Request $request): void
    {
        foreach (['phone', 'whatsapp'] as $key) {
            if (is_string($request->input($key))) {
                $request->merge([$key => strtr($request->input($key), [
                    '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                    '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                ])]);
            }
        }
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeNumbers($request);
        $data = $request->validate([
            'name'                      => 'nullable|string|max:255',
            'type'                      => 'required|in:مالك,وكيل,وسيط,مكتب,مطور,مشروع',
            'phone'                     => ['required', 'string', 'max:20', 'regex:/(\D*\d){4,}/'],
            'whatsapp'                  => ['nullable', 'string', 'max:20', 'regex:/(\D*\d){4,}/'],
            'email'                     => 'nullable|email',
            'city_id'                   => 'nullable|exists:cities,id',
            'address'                   => 'nullable|string',
            'exclusive_status'          => 'nullable|in:تم,لا,جاري,ملغي',
            'brokerage_status'          => 'nullable|in:تم,لا,جاري,ملغي',
            'auction_status'            => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'price_update_date'         => 'nullable|date',
            'agreement_end_date'        => 'nullable|date',
            'group'                     => 'nullable|in:A,B,C',
            'photo_status'              => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'design_status'             => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'video_status'              => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'publishing_status'         => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'sales_employee_owners_id'  => 'nullable|exists:employees,id',
            'sales_employee_leads_id'   => 'nullable|exists:employees,id',
            'notes'                     => 'nullable|string',
        ] + $this->requestRules(), self::MESSAGES);

        if (!$request->boolean('quick')) $this->assertComplete($request);

        $data['whatsapp'] ??= $data['phone'];
        $data['created_by'] = $request->user()->id;
        // اللي بيشوف ملاكه بس: المالك اللي بيضيفه بيتحدد إله، وإلا ما بيظهرله
        if ($request->user()->ownOwnersOnly()) $data['sales_employee_owners_id'] = $request->user()->id;
        $owner = Owner::create($data);

        // إشعار المدير
        NotificationLog::send(
            $request->user()->id,
            'تم إضافة مالك جديد',
            "تم إضافة المالك {$owner->name} برقم {$owner->owner_code}",
            'نجاح'
        );

        return $this->success($owner->load('city'), 'تم إضافة المالك بنجاح', 201);
    }

    // PUT /api/owners/{id}
    public function update(Request $request, int $id): JsonResponse
    {
        $owner = $this->writable($id);
        $this->normalizeNumbers($request);

        $data = $request->validate([
            'name'                     => 'sometimes|nullable|string|max:255',
            'type'                     => 'sometimes|in:مالك,وكيل,وسيط,مكتب,مطور,مشروع',
            'phone'                    => ['sometimes', 'string', 'max:20', 'regex:/(\D*\d){4,}/'],
            'whatsapp'                 => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/(\D*\d){4,}/'],
            'email'                    => 'nullable|email',
            'city_id'                  => 'nullable|exists:cities,id',
            'address'                  => 'nullable|string',
            'exclusive_status'         => 'nullable|in:تم,لا,جاري,ملغي',
            'brokerage_status'         => 'nullable|in:تم,لا,جاري,ملغي',
            'auction_status'           => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'price_update_date'        => 'nullable|date',
            'agreement_end_date'       => 'nullable|date',
            'group'                    => 'nullable|in:A,B,C',
            'photo_status'             => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'design_status'            => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'video_status'             => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'publishing_status'        => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'sales_employee_owners_id' => 'nullable|exists:employees,id',
            'sales_employee_leads_id'  => 'nullable|exists:employees,id',
            'notes'                    => 'nullable|string',
        ] + $this->requestRules(), self::MESSAGES);

        $this->assertComplete($request, $owner);

        // واتساب فاضي = نفس رقم التواصل
        if (array_key_exists('whatsapp', $data)) $data['whatsapp'] ??= $data['phone'] ?? $owner->phone;
        $owner->update($data);

        return $this->success($owner->fresh('city'), 'تم تحديث بيانات المالك');
    }

    // DELETE /api/owners/{id}
    public function destroy(int $id): JsonResponse
    {
        $owner = $this->writable($id);

        if ($owner->properties()->count() > 0) {
            return $this->error('لا يمكن حذف المالك لوجود عقارات مرتبطة به', 422);
        }

        $owner->delete();
        return $this->success(null, 'تم حذف المالك');
    }

    // GET /api/owners/{id}/properties — عقارات المالك (popup)
    public function properties(int $id): JsonResponse
    {
        $owner = Owner::findOrFail($id);
        $properties = $owner->properties()
            ->with('propertyType')
            ->select('id', 'property_code', 'name', 'property_type_id', 'status', 'listed_price')
            ->get();

        return $this->success([
            'owner'      => $owner->only(['id', 'name', 'owner_code']),
            'total'      => $properties->count(),
            'properties' => $properties,
        ]);
    }
}
