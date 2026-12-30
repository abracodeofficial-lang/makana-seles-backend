<?php

namespace App\Http\Controllers\API;

use App\Services\LeadRequestService;
use Illuminate\Support\Facades\DB;
use App\Models\{Lead, LeadRequestUpdate, NotificationLog, Employee, Owner, Property, PropertyType, OperationPropertyTypeAssignment};
use App\Support\PropertyCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeadController extends BaseController
{
    private const REQUEST_STATUSES = ['مفتوح', 'مغلق'];
    private const APPLICANT_TYPES  = ['مهتم', 'مشتري', 'مستأجر', 'وسيط', 'وكيل', 'مطور'];
    private const FOLLOW_UP_STATUSES = ['اليوم', 'قادم', 'متأخر'];

    // بيانات العقار اللي بتنعرض مع المهتم: الكود - الحي - المنطقة - السعر - النوع
    private const PROPERTY_SUMMARY      = 'properties:id,property_code,property_type_id,city_id,neighborhood_id,listed_price';
    private const PROPERTY_SUMMARY_RELS = ['properties.propertyType:id,name', 'properties.city:id,name', 'properties.neighborhood:id,name'];

    public function applyFilters($query, Request $request)
    {
        $query->visibleTo(auth()->user()); // كل موظف مهتمينه بس، بالجدول والأرقام والتصدير والرسائل الجماعية
        if ($request->search)        $query->where(function($q) use ($request) {
            $q->where('name','like',"%{$request->search}%")
              ->orWhere('phone','like','%' . \App\Support\Phone::strip($request->search) . '%')
              ->orWhere('lead_code','like',"%{$request->search}%")
              ->orWhereHas('properties', fn($p) => $p->matchCode($request->search));
        });
        if ($request->classification)    $query->where('classification', $request->classification);
        if ($request->request_status)    $query->where('request_status', $request->request_status);
        if ($request->update_status)     $query->where('update_status', $request->update_status);
        if ($request->property_type_id)  $query->where('property_type_id', $request->property_type_id);
        if ($request->employee_id)       $query->where('operation_employee_id', $request->employee_id);
        if ($request->specialist_id)     $query->where('broker_employee_id', $request->specialist_id);
        if ($request->operation_status)  $query->where('operation_status', $request->operation_status);
        if ($request->specialist_stage)  $query->where('specialist_stage', $request->specialist_stage);
        if ($request->name)              $query->where('name', 'like', "%{$request->name}%");
        if ($request->phone)             $query->where('phone', 'like', '%' . \App\Support\Phone::strip($request->phone) . '%');
        if ($request->budget_min)        $query->where('budget', '>=', $request->budget_min);
        if ($request->budget_max)        $query->where('budget', '<=', $request->budget_max);
        if ($request->date_from)         $query->whereDate('created_at', '>=', $request->date_from);
        if ($request->date_to)           $query->whereDate('created_at', '<=', $request->date_to);
        if ($request->seriousness_level) $query->where('seriousness_level', $request->seriousness_level);
        if ($request->follow_up_from)    $query->whereDate('follow_up_date', '>=', $request->follow_up_from);
        if ($request->follow_up_to)      $query->whereDate('follow_up_date', '<=', $request->follow_up_to);
        if ($request->source)            $query->where('source', $request->source);
        if ($request->applicant_type)    $query->where('applicant_type', $request->applicant_type);
        if ($request->city_id)           $query->where('city_id', $request->city_id);
        if ($request->neighborhood_id)   $query->where('neighborhood_id', $request->neighborhood_id);
        if ($request->direction)         $query->where('direction', $request->direction);
        if ($request->price_category)    $query->where('price_category', $request->price_category);
        // حالة المتابعة: اليوم / قادم / متأخر — للطلبات المفتوحة بس (المغلق ما إله متابعة)
        if (in_array($request->follow_up_status, self::FOLLOW_UP_STATUSES, true)) {
            $today = now(config('app.business_timezone'))->toDateString();
            $op = ['اليوم' => '=', 'قادم' => '>', 'متأخر' => '<'][$request->follow_up_status];
            $query->where(fn($q) => $q->whereNull('request_status')->orWhere('request_status', '!=', 'مغلق'))
                  ->whereNotNull('follow_up_date')->whereDate('follow_up_date', $op, $today);
        }

        return $query;
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->applyFilters(Lead::with([
            'propertyType:id,name',
            'city:id,name',
            'operationEmployee:id,full_name',
            'brokerEmployee:id,full_name',
            'createdBy:id,full_name',
            self::PROPERTY_SUMMARY,
            ...self::PROPERTY_SUMMARY_RELS,
        ]), $request);

        // إحصائيات وتوزيعات — بتتبع نفس الفلاتر المطبّقة على الجدول.
        // كل قسم بوكسات بيتجاهل فلتره الخاص (حتى لما تختار قيمة، باقي القيم ما بتصير صفر).
        $base        = fn() => $this->applyFilters(Lead::query(), $request);
        $baseWithout = fn(string $key) => $this->applyFilters(Lead::query(), new Request($request->except([$key, 'page'])));
        $countBy     = fn(string $filterKey, string $column) => $baseWithout($filterKey)
            ->selectRaw("$column as k, count(*) as c")->whereNotNull($column)->groupBy($column)->pluck('c', 'k');

        $stats = [
            'total'        => $base()->count(),
            'serious'      => $base()->where('classification','جاد')->count(),
            'today_visits' => \App\Models\Visit::whereDate('visit_date', today())
                                ->whereIn('lead_id', $base()->select('leads.id'))->count(),
            'inquiries'    => $base()->where('update_status', \App\Models\InterestLevel::named('inquiry'))->count(),
        ];

        $fixed = fn(array $values, $counts) => collect($values)
            ->map(fn($v) => ['label' => $v, 'count' => (int) ($counts[$v] ?? 0)])->values();

        $byBudget    = $fixed(\App\Support\PriceCategories::labels(), $countBy('price_category', 'price_category'));
        $byDirection = $fixed(\App\Support\Directions::SHOWN, $countBy('direction', 'direction'));
        $byStatus    = $fixed(self::REQUEST_STATUSES, $countBy('request_status', 'request_status'));
        $byApplicant = $fixed(self::APPLICANT_TYPES, $countBy('applicant_type', 'applicant_type'));
        $byFollowUp  = collect(self::FOLLOW_UP_STATUSES)->map(fn($v) => ['label' => $v,
            'count' => $this->applyFilters(Lead::query(), new Request(array_merge($request->except(['follow_up_status', 'page']), ['follow_up_status' => $v])))->count()])->values();

        $typeCounts = $countBy('property_type_id', 'property_type_id');
        $byType = PropertyType::orderBy('id')->get(['id', 'name', 'is_active'])
            ->filter(fn($t) => $t->is_active || isset($typeCounts[$t->id]))
            ->map(fn($t) => ['id' => $t->id, 'label' => $t->name, 'count' => (int) ($typeCounts[$t->id] ?? 0)])->values();

        // الأوبريشن: المخصصين من الإعدادات + أي حدا عنده مهتمين كأوبريشن
        $opCounts = $countBy('employee_id', 'operation_employee_id');
        $opIds = OperationPropertyTypeAssignment::pluck('employee_id')
            ->merge(Lead::whereNotNull('operation_employee_id')->distinct()->pluck('operation_employee_id'))->unique();
        $byOperation = Employee::whereIn('id', $opIds)->orderBy('full_name')->get(['id', 'full_name'])
            ->map(fn($e) => ['id' => $e->id, 'label' => $e->short_name, 'count' => (int) ($opCounts[$e->id] ?? 0)])->values();

        // الأخصائيين: أي حدا انحوّلوله مهتمين
        $spCounts = $countBy('specialist_id', 'broker_employee_id');
        $spIds = Lead::whereNotNull('broker_employee_id')->distinct()->pluck('broker_employee_id')
            ->merge(\App\Models\SpecialistPropertyTypeAssignment::pluck('employee_id'))->unique();
        $bySpecialist = Employee::whereIn('id', $spIds)->orderBy('full_name')->get(['id', 'full_name'])
            ->map(fn($e) => ['id' => $e->id, 'label' => $e->short_name, 'count' => (int) ($spCounts[$e->id] ?? 0)])->values();

        $ownOnly = $request->user()->ownLeadsOnly();
        return response()->json([
            'status'        => true,
            'stats'         => $stats,
            'by_budget'     => $byBudget,
            'by_direction'  => $byDirection,
            'by_status'     => $byStatus,
            'by_applicant'  => $byApplicant,
            'by_follow_up'  => $byFollowUp,
            'by_type'       => $byType,
            'by_operation'  => $ownOnly ? [] : $byOperation,
            'own_only'      => $ownOnly,
            'by_specialist' => $bySpecialist,
            'data'          => $query->latest()->latest('id')->paginate(15)->toArray(),
        ]);
    }

    // GET /api/leads/export — كل السجلات المطابقة للفلاتر، بدون تقسيم صفحات
    public function export(Request $request): JsonResponse
    {
        $records = $this->applyFilters(Lead::with([
            'propertyType:id,name',
            'city:id,name',
            'operationEmployee:id,full_name',
            'brokerEmployee:id,full_name',
        ]), $request)->latest()->latest('id')->get();

        return $this->success($records);
    }

    public function show(int $id): JsonResponse
    {
        $lead = Lead::with([
            'propertyType','city','neighborhood',
            'paymentMethod','operationEmployee:id,full_name','brokerEmployee:id,full_name', // الاسم بس: سجل الموظف فيه الراتب
            'createdBy:id,full_name','visits.property:id,name,property_code','visits.assignedEmployee:id,full_name','visits.resultBy:id,full_name',
            self::PROPERTY_SUMMARY, ...self::PROPERTY_SUMMARY_RELS,
        ])->findOrFail($id);
        // مهتم ما إله طلبات لسا → ننشئله (طلب لكل عقار مربوط أو طلب عام)
        if (!$lead->requests()->exists()) {
            LeadRequestService::ensureRequests($lead, $lead->created_by);
            LeadRequestService::syncLead($lead);
        }
        $lead->setRelation('requests', $lead->requests()->with(LeadRequestController::WITH)->get());
        $lead->requests->each(fn($r) => $r->setAttribute('can_assign_specialist', (bool) auth()->user()?->canAssignSpecialist($r)));
        $lead->follow_up_status_computed = $lead->follow_up_status;
        return $this->success($lead);
    }

    private const ADDED_DATE_MESSAGES = [
        'applicant_type.required' => 'اختار صفة المتقدم', 'source.required' => 'اختار مصدر الطلب', 'added_date.required' => 'تاريخ الإضافة مطلوب',
        'added_date.before_or_equal' => 'تاريخ الإضافة ما بيصير بعد اليوم', 'added_date.*' => 'تاريخ الإضافة مش صحيح',
    ];
    private function addedDateRule(): array
    {
        return ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:' . now(config('app.business_timezone'))->toDateString()];
    }

    // تاريخ الإضافة اللي بيكتبه الموظف (حقل "تاريخ الإضافة التجريبي" رجع): بيظهر بكل الجداول والأرقام. فاضي أو نفس اليوم = بدون تغيير
    private function setAddedDate(Lead $lead, ?string $date): void
    {
        if (!$date || $lead->created_at?->copy()->setTimezone(config('app.business_timezone'))->toDateString() === $date) return;
        $lead->forceFill([
            'legacy_created_at' => $lead->legacy_created_at ?? $lead->created_at, // وقت التسجيل الأصلي محفوظ
            'trial_added_date'  => $date,
            'created_at'        => $date . ' 09:00:00', // الظهر بالرياض: نفس اليوم بالتوقيتين
        ])->save();
    }

    // المدير، أو اللي معه هالصلاحية على المهتمين
    private function mustBeAllowed(Request $request, string $action): void
    {
        $u = $request->user();
        abort_unless($u->isAdmin() || $u->hasPermission('leads', 'approve') || $u->hasPermission('leads', $action), 403, 'ما عندك صلاحية');
    }

    public function store(Request $request): JsonResponse
    {
        $this->mustBeAllowed($request, 'add');
        $data = $request->validate([
            'name'                  => 'nullable|string|max:255',
            'phone'                 => 'required|string|max:20',
            'applicant_type'        => 'required|in:مهتم,مشتري,مستأجر,وسيط,وكيل,مطور',
            'source'                => 'required|string',
            'property_type_id'      => 'nullable|exists:property_types,id',
            'direction'             => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\Directions::ALLOWED)],
            'city_id'               => 'nullable|exists:cities,id',
            'neighborhood_id'       => 'nullable|exists:neighborhoods,id',
            'offered_price'         => 'nullable|numeric',
            'budget'                => 'nullable|numeric',
            'price_category'        => ['nullable', \Illuminate\Validation\Rule::in(\App\Support\PriceCategories::labels())],
            'classification'        => 'nullable|in:جاد,استفسار,بحث',
            'seriousness_level'     => 'nullable|in:1,2,3,4',
            'purchase_goal'         => 'nullable|in:استثمار,سكن,سكن واستثمار',
            'payment_method_id'     => 'nullable|exists:payment_methods,id',
            'operation_employee_id' => 'required|exists:employees,id',
            'broker_employee_id'    => 'nullable|exists:employees,id',
            'follow_up_date'        => 'nullable|required_with:update_notes|date',
            'update_notes'          => 'nullable|string',
            'request_status'        => 'nullable|in:مفتوح,مغلق',
            'update_status'         => ['required', \Illuminate\Validation\Rule::in(\App\Models\InterestLevel::allowed())],
            'update_date'           => 'nullable|date',
            'added_date'            => $this->addedDateRule(),
            'property_ids'          => 'required|array|min:1',
            'property_ids.*'        => 'integer|exists:properties,id',
        ], self::ADDED_DATE_MESSAGES + [
            'follow_up_date.required_with'   => 'حدد موعد المتابعة الجاية',
            'operation_employee_id.required' => 'اختار موظف الأوبريشن',
            'update_status.required'         => 'اختار درجة الاهتمام',
            'property_ids.required'          => 'كود العقار إلزامي: اختار العقار أو أضف عقار جديد',
        ]);
        $data['created_by'] = $request->user()->id;
        unset($data['property_ids'], $data['added_date']);
        $lead = $this->phoneLock(fn() => DB::transaction(function () use ($data, $request) {
            $lead = Lead::create($data);
            $this->setAddedDate($lead, $request->input('added_date'));
            $this->syncProperties($lead, $request->input('property_ids') ?? []);
            LeadRequestService::ensureRequests($lead);
            // أول تحديث بيتسجل على أول طلب باسم اللي أضاف المهتم
            if (trim((string) ($data['update_notes'] ?? '')) !== '') {
                $lead->requests()->first()->updates()->create([
                    'employee_id'         => $request->user()->id,
                    'type'                => 'note',
                    'channel'             => in_array($request->input('first_channel'), LeadRequestUpdate::CHANNELS, true) ? $request->input('first_channel') : 'اتصال',
                    'body'                => trim($data['update_notes']),
                    'next_follow_up_date' => $data['follow_up_date'] ?? null,
                ]);
            }
            LeadRequestService::syncLead($lead);
            return $lead;
        }));
        return $this->success($lead->load(['propertyType', 'city', self::PROPERTY_SUMMARY, ...self::PROPERTY_SUMMARY_RELS]), 'تم إضافة المهتم بنجاح', 201);
    }

    // درجة الاهتمام بتتبع مرحلة الرحلة لحالها، وتعديلها بالإيد للأدمن بس
    private const LEVEL_LOCKED = 'درجة الاهتمام بتتغير لحالها مع رحلة العميل، وتعديلها للأدمن بس';

    public function update(Request $request, int $id): JsonResponse
    {
        $lead = Lead::findOrFail($id);
        if ($request->has('update_status') && $request->input('update_status') !== $lead->update_status) {
            abort_unless($request->user()->isAdmin(), 403, self::LEVEL_LOCKED);
        }
        $request->validate([
            'name'           => 'nullable|string|max:255',
            'applicant_type' => 'sometimes|required|in:' . implode(',', self::APPLICANT_TYPES),
            'request_status' => 'nullable|in:مفتوح,مغلق',
            'update_status'  => ['nullable', \Illuminate\Validation\Rule::in(\App\Models\InterestLevel::allowed(Lead::whereKey($id)->value('update_status')))],
            'update_date'    => 'nullable|date',
            'follow_up_date' => 'nullable|date',
            'source'         => 'sometimes|required|string',
            'added_date'     => ['sometimes', ...$this->addedDateRule()],
            'property_ids'   => 'nullable|array',
            'property_ids.*' => 'integer|exists:properties,id',
        ], self::ADDED_DATE_MESSAGES);
        // الحالة والمتابعة والتحديثات والأخصائي صاروا على مستوى الطلب (سجل التحديثات) — ما بينعدّلوا من هون
        // والأوبريشن بيغيره المدير بس من الطلب نفسه
        $changes = $request->except(['added_date', 'lead_code', 'created_by', 'property_ids', 'update_notes', 'update_date', 'follow_up_date',
            'request_status', 'operation_status', 'operation_employee_id', 'specialist_stage', 'agreed_amount', 'broker_employee_id', 'assigned_to_specialist_at']);
        $request->has('phone') ? $this->phoneLock(fn() => $lead->update($changes)) : $lead->update($changes);
        $this->setAddedDate($lead, $request->input('added_date'));
        if ($request->has('property_ids')) {
            // المهتمين القدامى بدون عقار بيضلوا يتعدلوا، بس اللي عليه عقار ما بيصير بدون
            if (!$request->input('property_ids') && $lead->properties()->exists()) return $this->error('كود العقار إلزامي، ضيف عقار بدل اللي شلته', 422);
            $this->syncProperties($lead, $request->input('property_ids') ?? []);
            LeadRequestService::ensureRequests($lead);
        }
        // تغيير "حالة الطلب" من جدول المهتمين: الإغلاق بيسكّر كل طلباته المفتوحة، والفتح بيرجّع آخر طلب — مع سطر بالسجل
        $status = $request->input('request_status');
        if ($status && $status !== $lead->request_status) {
            LeadRequestService::ensureRequests($lead);
            $closing = $status === 'مغلق';
            $targets = $closing
                ? $lead->requests()->where('request_status', '!=', 'مغلق')->get()
                : $lead->requests()->latest('id')->limit(1)->get();
            foreach ($targets as $r) {
                $r->update(['request_status' => $status, 'closed_at' => $closing ? now() : null]);
                LeadRequestService::log($r, $closing ? 'تم إغلاق الطلب (من جدول المهتمين)' : 'تم إعادة فتح الطلب (من جدول المهتمين)');
            }
        }
        LeadRequestService::syncLead($lead);
        return $this->success($lead->fresh()->load([self::PROPERTY_SUMMARY, ...self::PROPERTY_SUMMARY_RELS]), 'تم تحديث بيانات المهتم');
    }

    // حفظ واحد بكل مرة، حتى لو اتنين ضافوا نفس الرقم بنفس اللحظة
    private function phoneLock(callable $fn)
    {
        return \Illuminate\Support\Facades\Cache::lock('lead-phone', 15)->block(10, $fn);
    }

    // GET /api/leads/phone-check?phone=&except= — هل الرقم مسجّل من قبل (تنبيه وقت الكتابة)
    public function phoneCheck(Request $request): JsonResponse
    {
        $taken = Lead::withPhone($request->query('phone'), $request->integer('except') ?: null);
        return $this->success(['taken' => (bool) $taken, 'message' => $taken?->takenMessage()]);
    }

    private function syncProperties(Lead $lead, array $ids): void
    {
        $old = $lead->properties()->pluck('property_code')->all();
        $lead->properties()->sync($ids);
        \App\Support\AuditTrail::relationChanged($lead, 'properties', $old, $lead->properties()->pluck('property_code')->all());
        $this->fillFromProperty($lead, $ids);
    }

    // نوع العقار والاتجاه والميزانية وفئة السعر بتنعبّى تلقائياً من أول عقار مربوط (ما عادت بالفورم)
    private function fillFromProperty(Lead $lead, array $ids): void
    {
        if (empty($ids)) return;
        $p = Property::find($ids[0]);
        if (!$p) return;
        $fill = ['property_type_id' => $p->property_type_id];
        if (in_array($p->direction, \App\Support\Directions::ALLOWED, true)) $fill['direction'] = $p->direction;
        if ($p->listed_price !== null && (float) $p->listed_price > 0) {
            $price = (float) $p->listed_price;
            $fill['budget'] = $price;
            $fill['price_category'] = \App\Support\PriceCategories::forPrice($price);
        }
        $lead->update(array_filter($fill, fn($v) => $v !== null));
    }

    // GET /api/leads/property-lookup?code=RE-2026-001 — بيانات عقار بالكود لربطه بالمهتم
    public function propertyLookup(Request $request): JsonResponse
    {
        $code = trim((string) $request->query('code', ''));
        if ($code === '') return $this->error('اكتب كود العقار', 422);

        $columns = ['id', 'property_code', 'property_type_id', 'city_id', 'neighborhood_id', 'listed_price'];
        $with    = ['propertyType:id,name', 'city:id,name', 'neighborhood:id,name'];

        $find = fn() => Property::with($with);
        $property = $find()->whereRaw('LOWER(property_code) = ?', [mb_strtolower($code)])->first($columns)
            // الـ F ممكن تنضاف أو تنشال مع نوع التسويق، والرقم نفسه
            ?? (preg_match('/^f?(\d{4})$/i', $code, $m) ? $find()->whereIn('property_code', [$m[1], 'F' . $m[1]])->first($columns) : null)
            // الكود القديم كامل
            ?? $find()->whereRaw('LOWER(legacy_property_code) = ?', [mb_strtolower($code)])->first($columns);
        // آخر الكود بس (مثلاً 015) وفي عقار واحد بينتهي فيه
        if (!$property) {
            $matches = $find()->where(fn($w) => $w->where('property_code', 'like', '%' . $code)->orWhere('legacy_property_code', 'like', '%-' . $code))->limit(2)->get($columns);
            if ($matches->count() === 1) $property = $matches->first();
        }
        if (!$property) return $this->error('ما في عقار بهاد الكود', 404);

        return $this->success($property);
    }

    // POST /api/leads/property — عقار من فورم المهتم (غالباً قديم ومش مضاف): النوع والحي والكود بالإيد، بدون قاعدة الأكواد.
    // بينحفظ بقسم العقارات، وما بينبعت للمراجعة ولا بينتشر قبل ما تكتمل بياناته
    public function propertyStore(Request $request): JsonResponse
    {
        $u = $request->user();
        abort_unless($u->isAdmin() || $u->hasPermission('leads', 'add') || $u->hasPermission('leads', 'edit'), 403);
        $request->merge(['property_code' => PropertyCode::typed($request->input('property_code'))]);
        $data = $request->validate([
            'property_type_id' => 'required|exists:property_types,id',
            'neighborhood_id'  => 'required|exists:neighborhoods,id',
            'property_code'    => PropertyCode::TYPED_RULES,
        ], ['property_type_id.*' => 'اختار نوع العقار', 'neighborhood_id.*' => 'اختار الحي'] + PropertyCode::TYPED_MESSAGES);

        $property = PropertyCode::locked(function () use ($data, $u) {
            PropertyCode::assertFree($data['property_code']);
            return Property::create($data + [
                'manual_code' => true,
                'city_id'     => \App\Models\Neighborhood::find($data['neighborhood_id'])->city_id,
                'name'        => \App\Models\PropertyType::find($data['property_type_id'])->name . ' للبيع',
                'status'      => 'متاح',
                'created_by'  => $u->id,
            ]);
        });
        return $this->success(Property::with(['propertyType:id,name', 'city:id,name', 'neighborhood:id,name'])
            ->find($property->id, ['id', 'property_code', 'property_type_id', 'city_id', 'neighborhood_id', 'listed_price']), "انضاف العقار بكود {$property->property_code}", 201);
    }

    // GET /api/leads/property-suggest?q=7 — اقتراحات أثناء الكتابة (اللي بيبلّش فيها الكود أول)
    public function propertySuggest(Request $request): JsonResponse
    {
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if ($q === '') return $this->success([]);

        $like = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q);
        $items = Property::with(['propertyType:id,name', 'city:id,name', 'neighborhood:id,name'])
            ->matchCode($like)
            ->orderByRaw('CASE WHEN LOWER(property_code) LIKE ? OR LOWER(property_code) LIKE ? THEN 0 ELSE 1 END', [$like . '%', 'f' . $like . '%'])
            ->orderByRaw('LENGTH(property_code)')
            ->orderBy('property_code')
            ->limit(10)
            ->get(['id', 'property_code', 'property_type_id', 'city_id', 'neighborhood_id', 'listed_price']);

        return $this->success($items);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->mustBeAllowed($request, 'delete');
        Lead::findOrFail($id)->delete();
        return $this->success(null, 'تم حذف المهتم');
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, self::LEVEL_LOCKED);
        $request->validate([
            'update_status'  => ['required', \Illuminate\Validation\Rule::in(\App\Models\InterestLevel::allowed(Lead::whereKey($id)->value('update_status')))],
            'update_notes'   => 'nullable|string',
            'follow_up_date' => 'nullable|date',
        ]);
        $lead = Lead::findOrFail($id);
        $lead->update([
            'update_status'  => $request->update_status,
            'update_notes'   => $request->update_notes,
            'update_date'    => today(),
            'follow_up_date' => $request->follow_up_date,
            'request_status' => $request->update_status === \App\Models\InterestLevel::named('sold') ? 'مغلق' : $lead->request_status,
        ]);
        return $this->success($lead->fresh(), 'تم تحديث الحالة');
    }

    // تحديث حالة الأوبريشن قبل التحويل للأخصائي
    public function updateOperationStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'operation_status' => 'required|in:' . implode(',', Lead::OPERATION_STATUSES),
        ]);
        $lead = Lead::findOrFail($id);
        $lead->update($data);
        return $this->success($lead->fresh(), 'تم تحديث حالة الأوبريشن');
    }

    // تحويل المهتم من الأوبريشن للأخصائي — يدوي، الأوبريشن يختار الأخصائي بنفسه
    public function assignSpecialist(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->canAssignSpecialist(), 403, 'تغيير الأخصائي للأوبريشن والأدمن بس');
        $data = $request->validate([
            'broker_employee_id' => 'required|exists:employees,id',
        ]);
        $lead = Lead::findOrFail($id);
        $lead->update([
            'broker_employee_id'        => $data['broker_employee_id'],
            'assigned_to_specialist_at' => now(),
            'specialist_stage'          => $lead->specialist_stage ?: Lead::SPECIALIST_STAGES[0],
        ]);

        NotificationLog::send(
            $data['broker_employee_id'],
            'مهتم جديد محوّل إليك',
            "تم تحويل المهتم {$lead->name} ({$lead->lead_code}) إليك من الأوبريشن.",
            'مهتم',
            "/leads?lead={$lead->id}"
        );

        return $this->success($lead->fresh()->load('brokerEmployee:id,full_name'), 'تم تحويل المهتم للأخصائي');
    }

    // تحديث مرحلة الأخصائي — مرن بالترتيب، الوضوح أهم من التسلسل الصارم
    public function updateSpecialistStage(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'specialist_stage' => 'required|in:' . implode(',', Lead::SPECIALIST_STAGES),
            'agreed_amount'    => 'required_if:specialist_stage,حجز|nullable|numeric|min:0',
        ]);
        $lead = Lead::findOrFail($id);
        $lead->update([
            'specialist_stage' => $data['specialist_stage'],
            'agreed_amount'    => $data['specialist_stage'] === 'حجز' ? $data['agreed_amount'] : $lead->agreed_amount,
        ]);

        if ($data['specialist_stage'] === 'حجز') {
            NotificationLog::sendToApprovers(
                'finance',
                'حجز جديد بحاجة لمتابعة',
                "المهتم {$lead->name} ({$lead->lead_code}) وصل لمرحلة حجز بمبلغ متفق عليه " .
                    number_format((float) $data['agreed_amount'], 2) . ' ريال.',
                'حجز',
                "/leads?lead={$lead->id}"
            );
        }

        return $this->success($lead->fresh(), 'تم تحديث مرحلة الأخصائي');
    }

    // لوحة الأوبريشن: عدد المهتمين والملاك النشطين لكل موظف أوبريشن
    public function operationDashboard(): JsonResponse
    {
        $employeeIds = collect()
            ->merge(Lead::whereNotNull('operation_employee_id')->pluck('operation_employee_id'))
            ->merge(Owner::whereNotNull('sales_employee_owners_id')->pluck('sales_employee_owners_id'))
            ->merge(\App\Models\OperationPropertyTypeAssignment::pluck('employee_id'))
            ->unique()
            ->values();

        $employees = Employee::whereIn('id', $employeeIds)
            ->with('operationPropertyTypeAssignments.propertyType:id,name')
            ->get(['id', 'full_name']);

        $data = $employees->map(function (Employee $employee) {
            return [
                'employee_id'         => $employee->id,
                'full_name'           => $employee->full_name,
                'property_types'      => $employee->operationPropertyTypeAssignments
                    ->pluck('propertyType.name')->filter()->values(),
                'active_leads_count'  => Lead::where('operation_employee_id', $employee->id)
                    ->where('request_status', 'مفتوح')->count(),
                'active_owners_count' => Owner::where('sales_employee_owners_id', $employee->id)->count(),
            ];
        })->values();

        return $this->success($data);
    }
}
