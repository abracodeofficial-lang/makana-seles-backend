<?php

namespace App\Http\Controllers\API;

use App\Models\{Property, PropertyDocument, PropertyType, NotificationLog};
use App\Support\PropertyCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PropertyController extends BaseController
{

    // أعمدة بالـDB ما بتقبل NULL (إلها قيمة افتراضية) — حقل فاضي بالفورم بيوصل null وبيعمل 500
    private const NOT_NULL_DEFAULTS = [
        'listed_price' => 0, 'net_price' => 0, 'price_per_meter' => 0, 'market_price_3months' => 0,
        'discount_amount' => 0, 'total_area' => 0, 'land_area' => 0, 'building_area' => 0,
        'mortgage_amount' => 0, 'annual_income' => 0, 'annual_return_rate' => 0, 'tenants_count' => 0,
        'rooms_count' => 0, 'bathrooms_count' => 0, 'halls_count' => 0, 'kitchens_count' => 0,
        'floors_count' => 0, 'units_count' => 1, 'street_width' => 0, 'building_age' => 0,
        'photos_count' => 0, 'commission_rate' => 0,
        'is_verified' => false, 'is_furnished' => false, 'has_pool' => false, 'has_garden' => false,
        'has_elevator' => false, 'has_internet' => false, 'has_security' => false, 'has_brokerage_contract' => false,
        'status' => 'متاح', 'mortgage_status' => 'غير مرهون', 'rental_status' => 'غير مؤجر', 'parking' => 'غير متوفر',
        'photo_status' => 'جديد', 'design_status' => 'جديد', 'video_status' => 'جديد', 'marketing_status' => 'جديد',
    ];

    // حقول "معلومات العقار" كلها إجبارية
    private const BASIC_REQUIRED = [
        'name' => 'اسم العقار', 'property_type_id' => 'نوع العقار', 'total_area_text' => 'المساحة', 'city_id' => 'المدينة', 'neighborhood_id' => 'الحي',
        'usage_type_id' => 'الاستخدام', 'marketing_type_id' => 'فئة العقارات', 'price_category' => 'فئة السعر',
        'location_category' => 'فئة المواقع', 'plot_number' => 'رقم القطعة', 'plan_number' => 'رقم المخطط', 'map_url' => 'رابط موقع العقار',
        'net_price' => 'السعر الصافي', 'listed_price' => 'سعر البيع',
        'trial_publish_date' => 'تاريخ النشر التجريبي', 'status' => 'الحالة',
    ];

    // بالتعديل: الحقل المبعوت ما بيصير فاضي (تغيير الحالة لحالها من الكرت بيضل شغال)
    private function requireBasicInfo(Request $request, bool $partial = false): void
    {
        $rules = [];
        foreach (self::BASIC_REQUIRED as $key => $label) {
            $rules[$key] = array_merge($partial ? ['sometimes'] : [], ['required'], match ($key) {
                'total_area_text', 'net_price', 'listed_price' => ['bail', 'numeric', 'gt:0'],
                'trial_publish_date'        => ['date'],
                default                     => [],
            });
        }
        // عمولة مكانة (بمعلومات المالك) اختيارية: 40، 50، ... 100، و0 = ما تحددت
        $rules['commission_rate'] = ['nullable', 'regex:/^(0|[4-9]0|100)(\.0+)?$/'];
        $request->validate($rules, ['required' => ':attribute: حقل مطلوب', 'gt' => ':attribute: حقل مطلوب', 'numeric' => ':attribute: لازم يكون رقم',
            'commission_rate.regex' => 'عمولة مكانة: اختار النسبة من القائمة'], self::BASIC_REQUIRED);
    }

    // عقار الهولد: الكود وتاريخ الإضافة بينكتبوا بالإيد (بالإضافة وبالتعديل). بيرجّع الكود والتاريخ الجاهزين للحفظ
    private function holdInput(Request $request, ?Property $current = null): array
    {
        $rule = $current ? 'sometimes' : 'bail';
        $request->merge(array_filter(['property_code' => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $request->input('property_code'))))], fn() => $request->has('property_code')));
        $request->validate([
            'property_code' => [$rule, 'required', 'string', 'max:30', 'regex:/^[\p{L}\p{N}][\p{L}\p{N} _\/-]*$/u'],
            'created_date'  => [$rule, 'required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:' . now(config('app.business_timezone'))->toDateString()],
        ], [
            'property_code.required' => 'اكتب كود العقار', 'property_code.max' => 'الكود طويل (30 حرف كحد أقصى)', 'property_code.regex' => 'الكود بيقبل حروف وأرقام و - _ / بس',
            'created_date.required' => 'حدد تاريخ الإضافة', 'created_date.before_or_equal' => 'تاريخ الإضافة ما بيصير بعد اليوم', 'created_date.*' => 'تاريخ الإضافة مش صحيح',
        ]);
        $out = [];
        if ($request->has('property_code')) {
            $code = $request->input('property_code');
            // 7190 وF7190 نفس العقار، والمحذوف كوده محجوز
            $same  = preg_match('/^F?(\d{4})$/', $code, $m) ? [$m[1], 'F' . $m[1]] : [$code];
            $taken = Property::withTrashed()->whereIn('property_code', $same)->when($current, fn($q) => $q->where('id', '!=', $current->id))->first(['id', 'property_code', 'deleted_at']);
            if ($taken) throw \Illuminate\Validation\ValidationException::withMessages(['property_code' => "الكود {$taken->property_code} مستخدم" . ($taken->deleted_at ? ' لعقار محذوف' : ' لعقار تاني')]);
            $out['property_code'] = $code;
        }
        // نفس اليوم المحفوظ ما بيتغير وقته
        if ($request->filled('created_date') && $request->input('created_date') !== $current?->created_at?->toDateString()) {
            $day = $request->input('created_date');
            $out['created_at'] = !$current && $day === now()->toDateString() ? now() : \Illuminate\Support\Carbon::parse($day)->setTime(12, 0);
        }
        return $out;
    }

    private function fillDefaults(array $data): array
    {
        foreach (self::NOT_NULL_DEFAULTS as $key => $default) {
            if (array_key_exists($key, $data) && $data[$key] === null) $data[$key] = $default;
        }
        return $data;
    }

    private const STATUSES = ['متاح', 'محجوز', 'مباع'];
    private const ADVERTISER_ROLES = ['مالك', 'وكيل', 'وسيط', 'مطور'];

    // النص الحر هو المصدر، والرقم بينحسب منه. طلب بالرقم بس (تبويب قديم مفتوح) بيلغي النص القديم
    private function resolveArea(array $data): array
    {
        if (array_key_exists('total_area_text', $data)) {
            $data['total_area'] = Property::parseArea($data['total_area_text']);
        } elseif (array_key_exists('total_area', $data)) {
            $data['total_area_text'] = null;
        }
        return $data;
    }

    // اللي ما عنده صلاحية الملاك ما بيوصله اسم المالك ولا جواله مع العقار
    private function hideOwners($properties)
    {
        if (!$this->seesOwners()) {
            foreach ($properties as $p) $p->makeHidden(['owner', 'owner_id', 'verificationImage', 'verification_image']);
        }
        return $properties;
    }

    private function seesOwners(): bool
    {
        return \Illuminate\Support\Facades\Gate::allows('owners.view');
    }

    private function applyFilters($query, Request $request)
    {
        $owners = $this->seesOwners();
        if ($request->search)       $query->where(function($q) use ($request, $owners) {
            $q->where('name', 'like', "%{$request->search}%")
              ->orWhere(fn($w) => $w->matchCode($request->search))
              ->orWhere('license_number', 'like', "%{$request->search}%")
              ->orWhere('plan_number', 'like', "%{$request->search}%")
              ->orWhere('plot_number', 'like', "%{$request->search}%")
              ->when($owners, fn($w) => $w->orWhereHas('owner', fn($o) => $o->where('name', 'like', "%{$request->search}%")));
        });
        if ($request->property_id)       $query->where('id', $request->property_id);
        if ($request->status)            $query->where('status', $request->status);
        if ($request->property_type_id)  $query->where('property_type_id', $request->property_type_id);
        if ($request->city_id)           $query->where('city_id', $request->city_id);
        if ($request->neighborhood_id)   $query->where('neighborhood_id', $request->neighborhood_id);
        if ($owners && $request->owner_id)          $query->where('owner_id', $request->owner_id);
        if ($request->is_verified !== null) $query->where('is_verified', $request->boolean('is_verified'));
        if ($request->marketing_type_id) $query->where('marketing_type_id', $request->marketing_type_id);
        if ($owners && $request->owner_name)        $query->whereHas('owner', fn($o) => $o->where('name', 'like', "%{$request->owner_name}%"));
        if ($request->date_from)         $query->whereDate('created_at', '>=', $request->date_from);
        if ($request->date_to)           $query->whereDate('created_at', '<=', $request->date_to);
        if ($request->direction)         $query->where('direction', $request->direction);
        if ($request->facade)            $query->where('facade', 'like', "%{$request->facade}%");
        if ($request->filled('has_brokerage_contract')) $query->where('has_brokerage_contract', (bool) $request->has_brokerage_contract);
        if ($request->price_min)         $query->where('listed_price', '>=', $request->price_min);
        if ($request->price_max)         $query->where('listed_price', '<=', $request->price_max);
        if ($request->code)              $query->matchCode($request->code);
        if ($owners && $request->advertiser_role) {
            $request->advertiser_role === 'none' ? $query->whereNull('advertiser_role') : $query->where('advertiser_role', $request->advertiser_role);
        }
        if ($request->created_by)        $request->created_by === 'none' ? $query->whereNull('created_by') : $query->where('created_by', $request->created_by);
        \App\Support\PriceCategories::apply($query, $request->price_range);
        \App\Support\PublishState::apply($query, $request->publish_state);
        if ($request->filled('is_hold')) $query->where('is_hold', $request->boolean('is_hold'));

        return $query;
    }

    // GET /api/properties
    public function index(Request $request): JsonResponse
    {
        $query = $this->applyFilters(Property::with(['createdBy:id,full_name', 
            'owner:id,name,owner_code,phone,whatsapp',
            'propertyType:id,name',
            'city:id,name',
            'neighborhood:id,name',
            'usageType:id,name',
            'images',
            'publications',
        ]), $request);

        // إحصائيات — بتتبع نفس الفلاتر المطبّقة على الجدول
        $base = fn() => $this->applyFilters(Property::query(), $request);

        $stats = [
            'total'           => $base()->count(),
            'available'       => $base()->where('status', 'متاح')->count(),
            'reserved'        => $base()->where('status', 'محجوز')->count(),
            'sold'            => $base()->where('status', 'مباع')->count(),
            'marketing'       => $base()->where('status', 'متاح')->count(), // الجاري تسويقها = المتاحة (حالة النشر انشالت من الفورم)
        ];

        // كل أنواع العقارات المضافة (حتى اللي عددها صفر) — بتنعرض كبوكسات وبتنفع كخيارات للفلتر
        // كل بوكسات القسم بتتجاهل فلتر القسم نفسه (حتى لما تختار نوع، باقي الأنواع ما بتصير صفر)
        $baseWithout = fn(string $key) => $this->applyFilters(Property::query(), new Request($request->except([$key, 'page'])));

        $typeCounts = $baseWithout('property_type_id')->selectRaw('property_type_id, count(*) as count')
            ->whereNotNull('property_type_id')->groupBy('property_type_id')
            ->pluck('count', 'property_type_id');
        $byType = PropertyType::orderBy('id')->get(['id', 'name', 'is_active'])
            ->filter(fn($t) => $t->is_active || isset($typeCounts[$t->id]))
            ->map(fn($t) => ['id' => $t->id, 'label' => $t->name, 'count' => (int) ($typeCounts[$t->id] ?? 0)])
            ->values();

        $dirCounts = $baseWithout('direction')->selectRaw('direction, count(*) as count')
            ->whereNotNull('direction')->groupBy('direction')
            ->pluck('count', 'direction');
        $byDirection = collect(\App\Support\Directions::SHOWN)
            ->map(fn($d) => ['label' => $d, 'count' => (int) ($dirCounts[$d] ?? 0)])
            ->values();

        $pubCounts = $baseWithout('publish_state')->selectRaw('workflow_status, count(*) as count')->groupBy('workflow_status')->pluck('count', 'workflow_status');
        $byPublish = collect(\App\Support\PublishState::STATES)
            ->map(fn($s, $k) => ['key' => $k, 'label' => $s['label'], 'count' => (int) ($pubCounts[$s['workflow']] ?? 0)])->values();

        // عدد العقارات حسب عمود، وكل قسم بيتجاهل فلتره
        $countBy  = fn(string $col) => $baseWithout($col)->selectRaw("$col as k, count(*) as count")->groupBy($col)->get()->mapWithKeys(fn($r) => [$r->k ?? 'none' => (int) $r->count]);
        $statuses = $countBy('status');
        $byStatus = collect(self::STATUSES)->map(fn($v) => ['id' => $v, 'label' => $v, 'count' => $statuses[$v] ?? 0])->values();
        $byPrice  = collect(\App\Support\PriceCategories::LABELS)
            ->map(fn($label, $k) => ['id' => $k, 'label' => $label, 'count' => \App\Support\PriceCategories::apply($baseWithout('price_range'), $k)->count()])->values();
        // صفة المالك من بياناته، فبتوصل بس للي بيشوف الملاك
        $roles    = $this->seesOwners() ? $countBy('advertiser_role') : collect();
        $byRole   = collect(self::ADVERTISER_ROLES)->map(fn($v) => ['id' => $v, 'label' => $v, 'count' => $roles[$v] ?? 0])
            ->push(['id' => 'none', 'label' => 'بدون صفة', 'count' => $roles['none'] ?? 0])->values();
        $creators = $countBy('created_by');
        $names    = \App\Models\Employee::withTrashed()->whereIn('id', $creators->keys()->filter(fn($k) => $k !== 'none'))->pluck('full_name', 'id');
        $byCreator = $creators->map(fn($n, $k) => ['id' => (string) $k, 'label' => $k === 'none' ? 'بدون موظف' : ($names[$k] ?? "#$k"), 'count' => $n])->sortByDesc('count')->values();

        $page = $query->latest()->paginate(12);
        $this->hideOwners($page->getCollection());
        \App\Support\PublishState::attach($page->getCollection());
        // القائمة بتحتاج صورة وحدة بس (الغلاف إذا موجود)
        $page->getCollection()->each(function ($p) {
            $p->setAttribute('thumbnail', $p->images->first()?->url);
            $p->unsetRelation('images');
        });

        return response()->json([
            'status'       => true,
            'stats'        => $stats,
            'by_type'      => $byType,
            'by_direction' => $byDirection,
            'by_publish'   => $byPublish,
            'by_status'    => $byStatus,
            'by_price'     => $byPrice,
            'by_role'      => $this->seesOwners() ? $byRole : [],
            'by_creator'   => $byCreator,
            'data'         => $page->toArray(),
        ]);
    }

    // GET /api/properties/export — كل السجلات المطابقة للفلاتر، بدون تقسيم صفحات
    public function export(Request $request): JsonResponse
    {
        $records = $this->applyFilters(Property::with([
            'owner:id,name,owner_code',
            'propertyType:id,name',
            'city:id,name',
            'neighborhood:id,name',
            'publications',
        ]), $request)->latest()->get();
        \App\Support\PublishState::attach($records);

        return $this->success($this->hideOwners($records));
    }

    // GET /api/properties/{id}
    public function show(int $id): JsonResponse
    {
        $property = Property::with([
            'owner', 'propertyType', 'marketingType', 'usageType',
            'city', 'neighborhood', 'documents', 'images', 'verificationImage', 'publications',
            'assignedEmployee:id,full_name,phone',
            'createdBy:id,full_name',
        ])->findOrFail($id);
        $this->hideOwners([$property]);
        \App\Support\PublishState::attach([$property]);

        return $this->success($property);
    }

    // GET /api/properties/next-code?marketing_type_id=&marketing_agreement= — الكود المتوقع بالفورم (الأكيد بيتحدد عند الحفظ)
    public function nextCode(Request $request): JsonResponse
    {
        $data = $request->validate(['marketing_type_id' => 'required|exists:marketing_types,id', 'marketing_agreement' => 'nullable|string']);
        return $this->success(['code' => PropertyCode::next((int) $data['marketing_type_id'], $data['marketing_agreement'] ?? null)]);
    }

    // POST /api/properties
    public function store(Request $request): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        // عقار جديد من حدا مش من فريق الملاك بيبدأ متاح
        if (!$request->user()->canChangePropertyStatus()) $request->merge(['status' => 'متاح']);
        $this->requireBasicInfo($request);
        $data = $request->validate([
            // المعلومات الأساسية
            'name'               => 'required|string|max:255',
            'trial_publish_date'  => 'nullable|string|max:100',
            'property_type_id'   => 'required|exists:property_types,id',
            'marketing_type_id'  => 'nullable|exists:marketing_types,id',
            'usage_type_id'      => 'nullable|exists:usage_types,id',
            'status'             => 'nullable|in:متاح,محجوز,مباع',
            'source'             => 'nullable|string',
            // التسعير
            'listed_price'       => 'nullable|numeric|min:0',
            'net_price'          => 'nullable|numeric|min:0',
            'market_price_3months'   => 'nullable|numeric',
            'market_price_note'      => 'nullable|string',
            'discount_amount'        => 'nullable|numeric|min:0',
            // المساحة
            'total_area'         => 'nullable|numeric|min:0',
            'total_area_text'    => 'nullable|string|max:50',
            'land_area'         => 'nullable|numeric',
            'building_area'      => 'nullable|numeric',
            // الموقع
            'city_id'            => 'nullable|exists:cities,id',
            'neighborhood_id'    => 'nullable|exists:neighborhoods,id',
            'street'             => 'nullable|string',
            'building_number'    => 'nullable|string',
            'direction'          => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\Directions::ALLOWED)],
            'facade'             => 'nullable|string|max:100',
            'has_brokerage_contract' => 'nullable|boolean',
            'license_number'     => 'nullable|string|max:50',
            'ad_license_expiry'  => 'nullable|date',
            'fal_license_number' => 'nullable|string|max:50',
            'listing_purpose'    => 'nullable|in:بيع,إيجار',
            'location_category'  => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\Directions::ALLOWED)],
            'sign_suitable'      => 'nullable|boolean',
            'is_opportunity'     => 'nullable|boolean',
            'sign_status'        => 'nullable|in:توجد لوحة مكانة,توجد لوحة وسيط,لا توجد لوحة',
            'published_site'     => 'nullable|boolean',
            'published_aqar'     => 'nullable|boolean',
            'published_bayut'    => 'nullable|boolean',
            'designs_url'        => 'nullable|url|max:500',
            'brochure_url'       => 'nullable|url|max:500',
            'tiktok_url'         => 'nullable|url|max:500',
            'rating_location'    => 'nullable|numeric|min:0|max:5',
            'rating_specs'       => 'nullable|numeric|min:0|max:5',
            'rating_price'       => 'nullable|numeric|min:0|max:5',
            'marketing_agreement'       => 'nullable|in:عقد وساطة,اتفاق مرن',
            'deed_number'               => 'nullable|string|max:100',
            'brokerage_contract_number' => 'nullable|string|max:100',
            'brokerage_contract_expiry' => 'nullable|date',
            'ad_license_url'            => 'nullable|url|max:2000',
            'commission_included'       => 'nullable|boolean',
            'commission_amount'         => 'nullable|numeric|min:0|max:9999999999',
            'price_update_date'         => 'nullable|date',
            'has_deal_90d'              => 'nullable|boolean',
            'licenses_90d'              => 'nullable|integer|between:0,3',
            'unit_models'               => 'nullable|array|max:30',
            'unit_models.*'             => 'array',
            'unit_models.*.name'        => 'nullable|string|max:50',
            'unit_models.*.area'        => 'nullable|numeric|min:0|max:9999999',
            'unit_models.*.floor'       => 'nullable|string|max:60',
            'unit_models.*.contents'    => 'nullable|string|max:500',
            'unit_models.*.price'       => 'nullable|numeric|min:0|max:9999999999',
            'warranties'                => 'nullable|string|max:3000',
            'units_count'               => 'nullable|integer|min:0|max:100000',
            'street_width_2'            => 'nullable|numeric|min:0|max:9999',
            'kitchen_type'              => 'nullable|string|max:30',
            'electricity_meters'        => 'nullable|integer|between:0,60000',
            'payment_methods'           => 'nullable|string|max:255',
            'available_documents'       => 'nullable|string|max:255',
            'contract_duration'         => 'nullable|string|max:255',
            'price_category'     => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\PriceCategories::labels())],
            'plan_number'        => 'nullable|string|max:50',
            'plot_number'        => 'nullable|string|max:50',
            'map_url'            => 'nullable|url',
            'latitude'           => 'nullable|numeric',
            'longitude'          => 'nullable|numeric',
            'nearby_places'      => 'nullable|string',
            // المالك
            'owner_id'           => 'nullable|exists:owners,id',
            'advertiser_role'    => 'nullable|in:مالك,وكيل,وسيط,مطور',
            'mortgage_status'    => 'nullable|in:مرهون,غير مرهون',
            'mortgage_amount'    => 'nullable|numeric',
            'rental_status'      => 'nullable|in:مؤجر,غير مؤجر,جزئي',
            'annual_income'      => 'nullable|numeric',
            'tenants_count'      => 'nullable|integer',
            'contract_end_date'  => 'nullable|date',
            'rental_info'        => 'nullable|string',
            // التفاصيل
            'rooms_count'        => 'nullable|integer',
            'bathrooms_count'    => 'nullable|integer',
            'halls_count'        => 'nullable|integer',
            'kitchens_count'     => 'nullable|integer',
            'floors_count'       => 'nullable|integer',
            'dimensions'         => 'nullable|string|max:255',
            'street_width'       => 'nullable|numeric',
            'building_age'       => 'nullable|integer',
            'is_furnished'       => 'nullable|boolean',
            'has_pool'           => 'nullable|boolean',
            'has_garden'         => 'nullable|boolean',
            'has_elevator'       => 'nullable|boolean',
            'parking'            => 'nullable|in:متوفر,غير متوفر',
            'ac_type'            => 'nullable|string',
            // المميزات والوسائط
            'description'        => 'nullable|string',
            'features'           => 'nullable|string',
            'components'         => 'nullable|string',
            'photos_url'         => 'nullable|url',
            'video_url'          => 'nullable|url',
            'virtual_tour_url'   => 'nullable|url',
            // التجهيز الفني
            'photo_status'       => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'design_status'      => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'video_status'       => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'marketing_status'   => 'nullable|in:جديد,تم,جاري,معلق,ملغي',
            'assigned_employee_id' => 'nullable|exists:employees,id',
            'commission_rate'    => 'nullable|numeric|min:0|max:100',
        ]);

        $data = $this->fillDefaults($this->resolveArea($data));
        $data['created_by'] = $request->user()->id;
        $hold = $request->boolean('is_hold');
        $property = PropertyCode::locked(function () use ($data, $hold, $request) {
            if ($hold) {
                $property = (new Property(['is_hold' => true] + $data))->forceFill($this->holdInput($request));
                $property->save();
                return $property;
            }
            $code = PropertyCode::next((int) $data['marketing_type_id'], $data['marketing_agreement'] ?? null);
            $data['description'] = PropertyCode::inDescription($data['description'] ?? null, $code);
            return Property::create(['property_code' => $code] + $data);
        });
        // العقار المكتمل بيروح لمراجعة المدير لحاله (اللي مش جاهز بينحفظ كمسودة)
        // والهولد ما بينبعت لحاله: زر الإرسال للمراجعة بيضل موجود لما يصير جاهز
        if (!$hold) app(\App\Services\Publishing\PublicationService::class)->submitForReview($property, $request->user());
        // العقار انضاف من مسودة: المسودة خلصت
        if ($request->filled('draft_id')) \App\Models\PropertyDraft::whereKey($request->integer('draft_id'))->delete();

        NotificationLog::send(
            $request->user()->id,
            'تم إضافة عقار جديد',
            "تم إضافة {$property->name} برقم {$property->property_code}",
            'نجاح',
            "/properties/{$property->id}"
        );

        return $this->success($property->load(['owner', 'propertyType', 'city']), $hold ? 'تم إضافة عقار الهولد' : 'تم إضافة العقار وإرساله لمراجعة المدير', 201);
    }

    // PATCH /api/properties/{id}/status — فريق أوبريشن الملاك والأدمن بس
    public function changeStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:متاح,محجوز,مباع']);
        Property::findOrFail($id)->update($data);
        return $this->success($data, 'تم تحديث حالة العقار');
    }

    // PUT /api/properties/{id}
    public function update(Request $request, int $id): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        $property = Property::findOrFail($id);
        // باقي الحقول بتنحفظ، والحالة بتضل زي ما هي للي مش من فريق الملاك
        $canStatus = $request->user()->canChangePropertyStatus();
        abort_if(!$canStatus && array_keys($request->all()) === ['status'], 403, 'حالة العقار بيغيرها فريق الملاك بس');
        $this->requireBasicInfo($request, true);
        $request->validate([
            'direction'          => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\Directions::ALLOWED)],
            'total_area_text'    => 'nullable|string|max:50',
            'trial_publish_date'  => 'nullable|string|max:100',
            'ad_license_expiry'  => 'nullable|date',
            'fal_license_number' => 'nullable|string|max:50',
            'listing_purpose'    => 'nullable|in:بيع,إيجار',
            'location_category'  => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\Directions::ALLOWED)],
            'sign_suitable'      => 'nullable|boolean',
            'is_opportunity'     => 'nullable|boolean',
            'sign_status'        => 'nullable|in:توجد لوحة مكانة,توجد لوحة وسيط,لا توجد لوحة',
            'published_site'     => 'nullable|boolean',
            'published_aqar'     => 'nullable|boolean',
            'published_bayut'    => 'nullable|boolean',
            'designs_url'        => 'nullable|url|max:500',
            'brochure_url'       => 'nullable|url|max:500',
            'tiktok_url'         => 'nullable|url|max:500',
            'rating_location'    => 'nullable|numeric|min:0|max:5',
            'rating_specs'       => 'nullable|numeric|min:0|max:5',
            'rating_price'       => 'nullable|numeric|min:0|max:5',
            'marketing_agreement'       => 'nullable|in:عقد وساطة,اتفاق مرن',
            'deed_number'               => 'nullable|string|max:100',
            'brokerage_contract_number' => 'nullable|string|max:100',
            'brokerage_contract_expiry' => 'nullable|date',
            'ad_license_url'            => 'nullable|url|max:2000',
            'commission_included'       => 'nullable|boolean',
            'commission_amount'         => 'nullable|numeric|min:0|max:9999999999',
            'price_update_date'         => 'nullable|date',
            'has_deal_90d'              => 'nullable|boolean',
            'licenses_90d'              => 'nullable|integer|between:0,3',
            'unit_models'               => 'nullable|array|max:30',
            'unit_models.*'             => 'array',
            'unit_models.*.name'        => 'nullable|string|max:50',
            'unit_models.*.area'        => 'nullable|numeric|min:0|max:9999999',
            'unit_models.*.floor'       => 'nullable|string|max:60',
            'unit_models.*.contents'    => 'nullable|string|max:500',
            'unit_models.*.price'       => 'nullable|numeric|min:0|max:9999999999',
            'warranties'                => 'nullable|string|max:3000',
            'units_count'               => 'nullable|integer|min:0|max:100000',
            'dimensions'                => 'nullable|string|max:255',
            'street_width_2'            => 'nullable|numeric|min:0|max:9999',
            'kitchen_type'              => 'nullable|string|max:30',
            'electricity_meters'        => 'nullable|integer|between:0,60000',
            'payment_methods'           => 'nullable|string|max:255',
            'available_documents'       => 'nullable|string|max:255',
            'contract_duration'         => 'nullable|string|max:255',
            'price_category'     => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\PriceCategories::labels())],
            'status'             => 'sometimes|required|in:متاح,محجوز,مباع',
        ]);
        $agreement = $property->marketing_agreement;
        $holdData  = $property->is_hold ? $this->holdInput($request, $property) : [];
        if ($holdData) $property->forceFill($holdData);
        $property->update($this->fillDefaults($this->resolveArea($request->except(array_merge(['property_code', 'legacy_property_code', 'created_by', 'is_hold'], $canStatus ? [] : ['status'])))));
        // الكود مقفول: بيتغير بس لما يتغير نوع التسويق (F)، أو لعقار لسا على الكود القديم وانحطت فئته
        // والهولد كوده زي ما انكتب
        if ($property->is_hold) {
        } elseif (!PropertyCode::valid($property->property_code)) {
            if ($property->marketing_type_id) PropertyCode::locked(fn() => $property->update([
                'legacy_property_code' => $property->legacy_property_code ?: $property->property_code,
                'property_code'        => PropertyCode::next((int) $property->marketing_type_id, $property->marketing_agreement),
            ]));
        } elseif ($property->marketing_agreement !== $agreement) {
            $property->update(['property_code' => PropertyCode::withFlag($property->property_code, $property->marketing_agreement)]);
        }
        if (PropertyCode::valid($property->property_code)) $property->update(['description' => PropertyCode::inDescription($property->description, $property->property_code)]);
        return $this->success($property->fresh(['owner', 'propertyType', 'city']), 'تم تحديث العقار');
    }

    // DELETE /api/properties/{id}
    public function destroy(int $id): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        $property = Property::findOrFail($id);
        if ($property->publications()->whereIn('status', ['published', 'needs_update', 'queued', 'publishing'])->exists()) {
            return $this->error('العقار منشور — أوقف نشره أول من صفحة النشر', 422);
        }
        $property->delete();
        return $this->success(null, 'تم حذف العقار');
    }

    // POST /api/properties/{id}/ready — إرسال العقار لمراجعة المدير (القديم أو المرفوض بعد التعديل)
    public function markReady(Request $request, int $id): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        $property = Property::findOrFail($id);
        if (!app(\App\Services\Publishing\PublicationService::class)->submitForReview($property, $request->user())) {
            return $this->error('العقار مُرسل للمراجعة أو منشور من قبل', 422);
        }

        return $this->success(null, 'تم إرسال العقار لمراجعة المدير');
    }

    // POST /api/properties/{id}/images
    public function uploadImages(Request $request, int $id): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        $property = Property::findOrFail($id);
        $request->validate([
            'kind'     => 'nullable|in:cover,poster,verify',
            'images'   => 'required|array|min:1|max:' . ($request->kind ? 1 : 20),
            'images.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:10240',
        ], ['images.*.image' => 'الملف لازم يكون صورة', 'images.*.max' => 'حجم الصورة أكبر من 10MB']);

        $next = (int) \App\Models\PropertyImage::where('property_id', $id)->max('sort_order');
        // الكفر والبوستر صورة وحدة لكل واحد: القديمة بتروح لسلة المحذوفات بعد ما تنرفع الجديدة
        $replaced = $request->kind ? \App\Models\PropertyImage::where('property_id', $id)->where('kind', $request->kind)->get() : collect();
        $saved = [];
        foreach ($request->file('images') as $file) {
            $saved[] = \App\Models\PropertyImage::create([
                'property_id' => $property->id,
                'file_path'   => $file->store("properties/{$id}/images", 'public'),
                'file_name'   => $file->getClientOriginalName(),
                'sort_order'  => ++$next,
                'kind'        => $request->kind,
            ]);
        }
        $replaced->each->delete();

        return $this->success($saved, 'تم رفع الصور', 201);
    }

    // DELETE /api/properties/{id}/images/{imageId}
    public function deleteImage(int $id, int $imageId): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        \App\Models\PropertyImage::where('property_id', $id)->findOrFail($imageId)->delete();
        return $this->success(null, 'تم حذف الصورة');
    }

    // POST /api/properties/{id}/documents
    public function uploadDocument(Request $request, int $id): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        $property = Property::findOrFail($id);

        // ملف المشروع: PDF وصور بس — فحص الامتداد ومحتوى الملف الفعلي مع بعض
        $fileRule = $request->type === PropertyDocument::PROJECT_FILE
            ? 'required|file|extensions:pdf,jpg,jpeg,png,webp|mimes:pdf,jpg,jpeg,png,webp|max:20480'
            : 'required|file|mimes:pdf,doc,docx,jpg,jpeg,png|max:10240';

        $request->validate([
            'file' => $fileRule,
            'type' => 'required|in:صك,رخصة بناء,مخططات,أخرى,' . PropertyDocument::PROJECT_FILE,
            'note' => 'nullable|string',
        ], [
            'file.extensions' => 'مسموح PDF وصور (JPG, PNG, WEBP) بس',
            'file.mimes'      => 'مسموح PDF وصور (JPG, PNG, WEBP) بس',
            'file.max'        => 'حجم الملف أكبر من الحد المسموح',
            'file.uploaded'   => 'تعذّر رفع الملف، ممكن حجمه أكبر من المسموح على السيرفر',
        ]);

        $file     = $request->file('file');
        $path     = $file->store("properties/{$id}/documents", 'public');
        $document = PropertyDocument::create([
            'property_id' => $id,
            'type'        => $request->type,
            'file_path'   => $path,
            'file_name'   => $file->getClientOriginalName(),
            'note'        => $request->note,
        ]);

        return $this->success($document, 'تم رفع المستند بنجاح', 201);
    }

    // GET /api/properties/{id}/documents/{docId}/file — فتح الملف لمسجلي الدخول
    public function documentFile(int $id, int $docId)
    {
        $doc = PropertyDocument::where('property_id', $id)->findOrFail($docId);
        abort_unless(Storage::disk('public')->exists($doc->file_path), 404, 'الملف مش موجود');

        return response()->file(Storage::disk('public')->path($doc->file_path), ['X-Content-Type-Options' => 'nosniff']);
    }

    // DELETE /api/properties/{id}/documents/{docId}
    public function deleteDocument(int $id, int $docId): JsonResponse
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('property.write'), 403, 'ليس لديك صلاحية لتعديل العقارات');
        $doc = PropertyDocument::where('property_id', $id)->findOrFail($docId);
        $doc->delete();   // حذف ناعم — الملف بيضل على القرص حتى ينفع الاسترجاع
        return $this->success(null, 'تم حذف المستند');
    }
}
