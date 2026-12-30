<?php

namespace App\Http\Controllers\API;

use App\Models\{Employee, Lead, LeadRequest, LeadRequestUpdate, NotificationLog, Visit};
use App\Services\LeadRequestService as Svc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// طلبات المهتم (مهتم × عقار) وسجل تحديثاتها
class LeadRequestController extends BaseController
{
    public const WITH = [
        'property:id,property_code,name,property_type_id,city_id,neighborhood_id,listed_price,status,map_url',
        'property.propertyType:id,name', 'property.city:id,name', 'property.neighborhood:id,name',
        'operationEmployee:id,full_name', 'brokerEmployee:id,full_name', 'handoverEmployee:id,full_name',
        'updates.employee:id,full_name', 'updates.editor:id,full_name', 'updates.revisions.editor:id,full_name',
    ];

    private function name(?int $id): string
    {
        return ($id ? Employee::withTrashed()->find($id)?->short_name : null) ?? '—';
    }

    // الإشعار تكميلي — فشله ما بيلغي العملية اللي انحفظت
    private function notify(callable $fn): void
    {
        try { $fn(); } catch (\Throwable $e) { report($e); }
    }

    private function done(LeadRequest $r, string $msg): JsonResponse
    {
        Svc::syncLead($r->lead);
        return $this->success($r->fresh()->load(self::WITH), $msg);
    }

    // الدور + مين الموظف: الموظف العادي دايماً على حاله، والمدير بيختار (فاضي = الكل).
    // بدون role: الأخصائي بتفتحله شاشة الأخصائي والباقي شاشة الأوبريشن
    private function scope(Request $request): array
    {
        $user    = $request->user();
        $manager = $user->isAdmin() || $user->hasPermission('leads', 'approve');
        $role    = $request->query('role');
        if (!in_array($role, ['operation', 'specialist'], true)) {
            $role = $manager || $user->is_specialist || LeadRequest::where('broker_employee_id', $user->id)->exists() ? 'specialist' : 'operation';
        }
        if ($user->isLimitedSpecialist()) $role = 'specialist';
        $col = $role === 'operation' ? 'operation_employee_id' : 'broker_employee_id';
        $who = $manager ? $request->query('employee_id') : $user->id;
        // موظف الأوبريشن بتبويب الأخصائي: عملاؤه اللي سلّمهم للأخصائيين بس، للمتابعة بدون تعديل
        $watch = !$manager && $role === 'specialist' && !$user->is_specialist && !LeadRequest::where('broker_employee_id', $user->id)->exists();
        $own = fn($q) => $watch
            ? $q->where('operation_employee_id', $who)->whereNotNull('broker_employee_id')
            : ($who ? $q->where($col, $who) : $q->whereNotNull($col));
        return [$role, $col, $manager, $who, $own, $watch];
    }

    // GET /api/lead-requests/clients?role=&employee_id=
    // كل طلبات الموظف (المفتوحة والمغلقة) — جدول "عملائي" وأرقام الداش بورد بينحسبوا منها
    public function clients(Request $request): JsonResponse
    {
        [$role, , , , $own] = $this->scope($request);
        $sold  = \App\Models\InterestLevel::named('sold');
        $today = now(config('app.business_timezone'))->toDateString();
        // مهتم باع بطلب معيّن: هاد الطلب بس بينحسب بيع، مش باقي طلباته
        $soldLeads = LeadRequest::where('specialist_stage', 'بيع')->pluck('lead_id')->flip();

        $rows = LeadRequest::whereHas('lead')
            ->where($own)
            ->with([
                'lead:id,lead_code,name,phone,applicant_type,update_status,classification,property_type_id,direction,price_category,created_at', 'lead.propertyType:id,name',
                'property:id,property_code,name',
                'operationEmployee:id,full_name', 'brokerEmployee:id,full_name',
            ])
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(function (LeadRequest $r) use ($today, $sold, $soldLeads) {
                $f = $r->follow_up_date?->toDateString();
                return [
                    'id'                 => $r->id,
                    'lead'               => $r->lead,
                    'property'           => $r->property,
                    'request_status'     => $r->request_status === 'مغلق' ? 'مغلق' : 'مفتوح',
                    'operation_status'   => $r->operation_status,
                    'handed_over'        => (bool) $r->broker_employee_id,
                    'specialist_stage'   => $r->specialist_stage ?: ($r->broker_employee_id ? Lead::SPECIALIST_STAGES[0] : null),
                    // بيع: وصل مرحلة البيع أو المهتم درجته "تم البيع"
                    'sold'               => $r->specialist_stage === 'بيع' || ($sold && $r->lead->update_status === $sold && !isset($soldLeads[$r->lead_id])),
                    'operation_employee' => $r->operationEmployee,
                    'broker_employee'    => $r->brokerEmployee,
                    'follow_up_date'     => $f,
                    'follow_up_state'    => !$f ? null : ($f === $today ? 'اليوم' : ($f < $today ? 'متأخر' : 'قادم')),
                    'created_at'         => $r->created_at,
                ];
            })
            // نفس التاريخ الظاهر بالجدول: إضافة المهتم، الأحدث أول
            ->sortByDesc(fn($r) => $r['lead']->created_at)->values();

        return response()->json(['status' => true, 'role' => $role, 'data' => $rows]);
    }

    // زيارات الموظف: زيارات عملائه بهالدور + الزيارات المسندة إله. المدير بدون اختيار موظف: الكل
    private function visitsQuery(string $col, bool $manager, $who, \Closure $own, bool $watch)
    {
        return Visit::whereHas('lead')->when(!$manager || $who || $col === 'broker_employee_id', fn($q) => $q->where(fn($w) => $w
            ->whereHas('lead.requests', fn($r) => $r->where($own))
            ->when($watch, fn($x) => $x, fn($y) => $y->when($who, fn($x) => $x->orWhere('assigned_employee_id', $who), fn($x) => $x->orWhereNotNull('assigned_employee_id')))));
    }

    // GET /api/lead-requests/visits?role=&employee_id= — "الزيارات المجدولة" بشاشة لوحتي
    public function visits(Request $request): JsonResponse
    {
        [$role, $col, $manager, $who, $own, $watch] = $this->scope($request);
        $today = now(config('app.business_timezone'))->toDateString();

        $rows = $this->visitsQuery($col, $manager, $who, $own, $watch)
            ->with(['lead:id,lead_code,name,phone', 'property:id,name,property_code', 'assignedEmployee:id,full_name'])
            ->orderBy('visit_date')->orderBy('visit_time')->get()
            ->map(function (Visit $v) use ($today) {
                $d = $v->visit_date->toDateString();
                return [
                    'id'                => $v->id,
                    'visit_code'        => $v->visit_code,
                    'lead'              => $v->lead,
                    'property'          => $v->property,
                    'location'          => $v->location,
                    'visit_date'        => $d,
                    'visit_time'        => $v->visit_time?->format('H:i'),
                    'assigned_employee' => $v->assignedEmployee,
                    'status'            => $v->status,
                    // متأخرة: عدّى موعدها ولسا ما تحدد إذا تمت أو لا
                    'state'             => in_array($v->status, Visit::CLOSED, true) ? $v->status
                        : ($d === $today ? 'اليوم' : ($d < $today ? 'متأخرة' : 'قادمة')),
                ];
            });
        return response()->json(['status' => true, 'role' => $role, 'data' => $rows]);
    }

    // PATCH /api/lead-requests/visits/{id} — { status } تأكيد/تمت/لم تتم/إلغاء، أو { sent: booking } انبعت الحجز للعميل، أو { visit_date, visit_time } تغيير الموعد
    public function visitStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status'     => 'required_without_all:sent,visit_date|in:مجدولة,مؤكدة,تمت,ملغية,لم تتم',
            'sent'       => 'nullable|in:booking',
            'visit_date' => 'nullable|date_format:Y-m-d|after_or_equal:' . now(config('app.business_timezone'))->toDateString(),
            'visit_time' => 'nullable|date_format:H:i',
        ], [
            'visit_date.after_or_equal' => 'تاريخ الزيارة لازم يكون اليوم أو بعده',
            'visit_date.date_format'    => 'تاريخ الزيارة مش صحيح',
            'visit_time.date_format'    => 'وقت الزيارة مش صحيح',
        ]);
        $user = $request->user();
        $visit = Visit::with('lead')->findOrFail($id);
        $mine = $user->isAdmin() || $user->hasPermission('leads', 'approve') || (int) $visit->assigned_employee_id === (int) $user->id
            || LeadRequest::where('lead_id', $visit->lead_id)
                ->where(fn($q) => $q->where('operation_employee_id', $user->id)->orWhere('broker_employee_id', $user->id))->exists();
        if (!$mine) return $this->error('الزيارة مش لعميل عندك', 403);

        $moved = 'اكتمل الحجز، والعميل انتقل لمرحلة الزيارة';
        // كل خطوة بتبين بسجل الطلب المشترك بين الأوبريشن والأخصائي
        $log = function (string $body) use ($visit) {
            $r = $visit->property_id ? LeadRequest::where('lead_id', $visit->lead_id)->where('property_id', $visit->property_id)->first() : null;
            if ($r) Svc::log($r, $body);
        };
        if (!empty($data['sent'])) {
            if ($visit->status !== 'مؤكدة') return $this->error('أكّد الحجز قبل ما ترسله للعميل', 422);
            $visit->update(['booking_sent_at' => now()]);
            $log("إرسال حجز الزيارة ({$visit->when}) للعميل على واتساب");
            return $this->success(null, DB::transaction(fn() => Svc::visitBooked($visit)) ? $moved : 'انحفظ بسجل الطلب');
        }
        if (!empty($data['visit_date'])) {
            if (in_array($visit->status, ['تمت', 'ملغية'], true)) return $this->error('الزيارة ' . ($visit->status === 'تمت' ? 'تمت' : 'ملغية') . '، ما بيتغير موعدها', 422);
            $old  = $visit->when;
            $sent = (bool) $visit->booking_sent_at;
            $visit->visit_date = $data['visit_date'];
            if ($request->has('visit_time')) $visit->visit_time = $data['visit_time'] ?? null;
            if ($visit->when === $old) return $this->success(null, 'الموعد نفسه، ما تغيّر شي');

            DB::transaction(function () use ($visit, $old, $log) {
                // ما تمت وتحدد لها موعد جديد: بترجع مجدولة. والحجز اللي انبعت كان بالموعد القديم فلازم ينبعت من جديد
                if ($visit->status === 'لم تتم') $visit->fill(['status' => 'مجدولة', 'result_by_id' => null, 'result_at' => null]);
                $visit->booking_sent_at = null;
                $visit->save();
                $log("تغيير موعد الزيارة من {$old} إلى {$visit->when}");
                $latest = Visit::where('lead_id', $visit->lead_id)->max('id');
                if ($visit->lead && (int) $latest === (int) $visit->id) $visit->lead->update(['visit_date' => $visit->visit_date->toDateString(), 'visit_status' => $visit->status]);
            });
            return $this->success(null, 'تغيّر موعد الزيارة' . ($sent ? '، ابعت الحجز للعميل من جديد' : ''));
        }
        if ($visit->status === $data['status']) return $this->success(null, 'تم تحديث حالة الزيارة');

        $done = DB::transaction(function () use ($visit, $data, $user, $log) {
            $result = in_array($data['status'], ['تمت', 'لم تتم'], true);
            $visit->update(['status' => $data['status'], 'result_by_id' => $result ? $user->id : null, 'result_at' => $result ? now() : null]);
            $log(match ($data['status']) {
                'مؤكدة'  => "تأكيد حجز الزيارة ({$visit->when})",
                'تمت'    => "تمت الزيارة ({$visit->when})",
                'لم تتم' => "الزيارة ما تمت ({$visit->when})",
                'ملغية'  => "إلغاء الزيارة ({$visit->when})",
                default  => "الزيارة رجعت مجدولة ({$visit->when})",
            });
            // ملخص المهتم بيمشي مع آخر زيارة إله بس
            $latest = Visit::where('lead_id', $visit->lead_id)->orderByDesc('visit_date')->orderByDesc('id')->value('id');
            if ($visit->lead && $latest === $visit->id) $visit->lead->update(['visit_status' => $data['status']]);
            return Svc::visitBooked($visit);
        });
        return $this->success(null, $done ? $moved : 'تم تحديث حالة الزيارة');
    }

    // GET /api/lead-requests/board?role=specialist|operation&employee_id=
    // شاشة "لوحتي": الموظف بيشوف طلباته بس، والأدمن/اللي عنده اعتماد المهتمين بيختار أي موظف أو الكل
    public function board(Request $request): JsonResponse
    {
        [$role, $col, $manager, $who, $own, $watch] = $this->scope($request);
        $today   = now(config('app.business_timezone'))->toDateString();

        $q = LeadRequest::query()
            ->whereHas('lead')
            ->where('request_status', '!=', 'مغلق')
            ->where($own);

        $items = $q->with([
                'lead:id,lead_code,name,phone,source',
                'property:id,property_code,name,property_type_id', 'property.propertyType:id,name',
                'operationEmployee:id,full_name', 'brokerEmployee:id,full_name',
            ])
            ->withCount(['updates as notes_count' => fn($u) => $u->where('type', 'note')])
            ->get();

        $notes = LeadRequestUpdate::whereIn('lead_request_id', $items->pluck('id'))->where('type', 'note')
            ->with('employee:id,full_name')->orderByDesc('created_at')->orderByDesc('id')->get();
        $lastNotes = $notes
            ->unique('lead_request_id')->keyBy('lead_request_id');

        $data = $items->map(function (LeadRequest $r) use ($lastNotes, $today) {
            $n = $lastNotes[$r->id] ?? null;
            $f = $r->follow_up_date?->toDateString();
            return [
                'id'               => $r->id,
                'lead'             => $r->lead,
                'property'         => $r->property,
                'operation_status' => $r->operation_status,
                'specialist_stage' => $r->specialist_stage ?: ($r->broker_employee_id ? Lead::SPECIALIST_STAGES[0] : null),
                'handed_over'      => (bool) $r->broker_employee_id,
                'handed_over_at'   => $r->handed_over_at,
                'agreed_amount'    => $r->agreed_amount,
                'operation_employee' => $r->operationEmployee,
                'broker_employee'  => $r->brokerEmployee,
                'follow_up_date'   => $f,
                'follow_up_state'  => !$f ? null : ($f === $today ? 'اليوم' : ($f < $today ? 'متأخر' : 'قادم')),
                'notes_count'      => $r->notes_count,
                'last_note'        => $n ? ['body' => $n->body, 'channel' => $n->channel, 'by' => $n->employee?->short_name, 'at' => $n->created_at] : null,
                'last_activity_at' => $n?->created_at ?? $r->updated_at,
            ];
        })->sortBy(fn($x) => $x['follow_up_date'] ?? '9999-12-31')->values();

        $mine = $data->where('handed_over', $role === 'specialist');
        $stats = [
            'open'    => $mine->count(),
            'today'   => $mine->where('follow_up_state', 'اليوم')->count(),
            'overdue' => $mine->where('follow_up_state', 'متأخر')->count(),
            'month'   => $role === 'specialist'
                // حجوزات هالشهر (حتى لو الطلب انسكّر بعدها)
                ? LeadRequest::whereHas('lead')->whereIn('specialist_stage', Lead::DEAL_STAGES)->where($own)
                    ->where('updated_at', '>=', now()->startOfMonth())->count()
                : LeadRequest::whereHas('lead')->when($who, fn($q) => $q->whereRaw(LeadRequest::creditSql('handed') . ' = ?', [$who]))->whereNotNull('broker_employee_id')
                    ->where('handed_over_at', '>=', now()->startOfMonth())->count(),
        ];

        // قائمة الموظفين للمدير (اللي عندهم طلبات بهالدور أو مخصصين بالإعدادات)
        $employees = [];
        if ($manager) {
            $assigned = $role === 'operation'
                ? \App\Models\OperationPropertyTypeAssignment::pluck('employee_id')
                : \App\Models\SpecialistPropertyTypeAssignment::pluck('employee_id')->merge(Employee::where('is_specialist', true)->pluck('id'));
            $ids = LeadRequest::whereNotNull($col)->distinct()->pluck($col)->merge($assigned)->unique();
            $employees = Employee::whereIn('id', $ids)->orderBy('full_name')->get(['id', 'full_name']);
        }

        return response()->json([
            'status'    => true,
            'role'      => $role,
            'manager'   => $manager,
            'readonly'  => $watch,
            'limited'   => $request->user()->isLimitedSpecialist(),
            'employee_id' => $who ? (int) $who : null,
            'employees' => $employees,
            'stats'     => $stats,
            'data'      => $data,
        ]);
    }

    // POST /api/leads/{id}/requests — طلب جديد لعقار تاني (أو عام بدون عقار)
    public function store(Request $request, int $leadId): JsonResponse
    {
        $lead = Lead::findOrFail($leadId);
        $data = $request->validate(['property_id' => 'nullable|integer|exists:properties,id'], [
            'property_id.exists' => 'العقار مش موجود',
        ]);
        $pid = $data['property_id'] ?? null;
        if ($pid && $lead->requests()->where('property_id', $pid)->where('request_status', '!=', 'مغلق')->exists()) {
            return $this->error('في طلب مفتوح لهاد العقار عند نفس المهتم', 422);
        }
        $r = DB::transaction(function () use ($lead, $pid) {
            if ($pid) $lead->properties()->syncWithoutDetaching([$pid]);
            return Svc::create($lead, $pid);
        });
        return $this->done($r, 'تم فتح طلب جديد');
    }

    // POST /api/lead-requests/{id}/updates — تحديث جديد (الكاتب والوقت تلقائي)
    public function addUpdate(Request $request, int $id): JsonResponse
    {
        $r = LeadRequest::findOrFail($id);
        $data = $request->validate([
            'body'                => 'required|string|max:5000',
            'channel'             => 'required|in:' . implode(',', LeadRequestUpdate::CHANNELS),
            'next_follow_up_date' => 'required|date_format:Y-m-d',
        ], ['body.required' => 'اكتب التحديث', 'channel.required' => 'اختار قناة التواصل', 'next_follow_up_date.required' => 'حدد موعد المتابعة الجاية']);

        DB::transaction(function () use ($r, $data, $request) {
            $r->updates()->create($data + ['employee_id' => $request->user()->id, 'type' => 'note']);
            $r->follow_up_date = $data['next_follow_up_date'];
            $r->touch();
            $r->save();
        });
        return $this->done($r, 'تم حفظ التحديث');
    }

    // POST /api/lead-requests/{id}/location — الموظف فتح رسالة لوكيشن العقار على واتساب للعميل (الإرسال من جواله، وهون بنسجّله بس)
    public function location(Request $request, int $id): JsonResponse
    {
        $r = LeadRequest::with(['property', 'lead'])->findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:255', 'visit_date' => 'nullable|date_format:Y-m-d', 'visit_time' => 'nullable|date_format:H:i'],
            ['name.required' => 'اكتب اسم العميل قبل إرسال اللوكيشن', 'visit_time.date_format' => 'وقت الزيارة مش صحيح', 'visit_date.date_format' => 'تاريخ الزيارة مش صحيح']);
        if (!$r->property?->map_url) return $this->error('ما في رابط موقع على هاد العقار', 422);

        // مهتم بدون اسم: الاسم اللي انكتب للرسالة بينحفظ بملفه (الأخصائي ما بيعدّل بيانات المهتم)
        if ($r->lead && blank($r->lead->name) && !$request->user()->isLimitedSpecialist()) $r->lead->update(['name' => trim($data['name'])]);

        $code = $r->property->property_code;
        Svc::log($r, "إرسال لوكيشن العقار {$code} للعميل على واتساب" . (!empty($data['visit_date']) ? " · الزيارة المتوقعة {$data['visit_date']}" . (!empty($data['visit_time']) ? " الساعة {$data['visit_time']}" : '') : ''));
        // إذا في زيارة محجوزة لنفس العقار، خطوة اللوكيشن فيها بتصير منجزة
        $visit = Visit::where('lead_id', $r->lead_id)->where('property_id', $r->property_id)->whereNotIn('status', Visit::CLOSED)->latest('id')->first();
        $visit?->update(['location_sent_at' => now()]);
        $moved = $visit && DB::transaction(fn() => Svc::visitBooked($visit));
        return $this->success(null, $moved ? 'اكتمل الحجز، والعميل انتقل لمرحلة الزيارة' : 'انحفظ بسجل الطلب');
    }

    // PUT /api/lead-request-updates/{id} — تعديل تحديث: النسخة القديمة بتنحفظ وباين مين عدّل
    public function editUpdate(Request $request, int $id): JsonResponse
    {
        $u = LeadRequestUpdate::with('request')->findOrFail($id);
        if ($u->type !== 'note') return $this->error('الأحداث التلقائية ما بتنعدّل', 422);

        $data = $request->validate([
            'body'                => 'required|string|max:5000',
            'channel'             => 'required|in:' . implode(',', LeadRequestUpdate::CHANNELS) . ',سابق',
            // التحديثات القديمة اللي بدون موعد بتنعدّل عادي، بس الموعد الموجود ما بينمسح
            'next_follow_up_date' => ($u->next_follow_up_date ? 'required' : 'nullable') . '|date_format:Y-m-d',
        ], ['body.required' => 'اكتب التحديث', 'next_follow_up_date.required' => 'حدد موعد المتابعة الجاية']);
        $data['next_follow_up_date'] = $data['next_follow_up_date'] ?? null;

        $same = trim($u->body) === trim($data['body']) && $u->channel === $data['channel']
            && optional($u->next_follow_up_date)->toDateString() === $data['next_follow_up_date'];
        if ($same) return $this->error('ما في تغيير', 422);

        DB::transaction(function () use ($u, $data, $request) {
            $u->revisions()->create([
                'body'                => $u->body,
                'channel'             => $u->channel,
                'next_follow_up_date' => $u->next_follow_up_date,
                'edited_by'           => $request->user()->id,
                'created_at'          => now(),
            ]);
            $u->update($data + ['edited_by' => $request->user()->id, 'edited_at' => now()]);

            // إذا هاد آخر تحديث بالطلب، موعد المتابعة الجديد بيمشي على الطلب
            $r = $u->request;
            $latest = $r->updates()->where('type', 'note')->first();
            if ($latest && $latest->id === $u->id) $r->update(['follow_up_date' => $data['next_follow_up_date']]);
        });
        return $this->done($u->request, 'تم تعديل التحديث');
    }

    // PATCH /api/lead-requests/{id}/handover — تسليم الطلب كامل للأخصائي
    public function handover(Request $request, int $id): JsonResponse
    {
        $r = LeadRequest::with('lead', 'property:id,property_code')->findOrFail($id);
        abort_unless($request->user()->canAssignSpecialist($r), 403, 'تغيير الأخصائي للأوبريشن والأدمن بس');
        $data = $request->validate(['broker_employee_id' => 'required|exists:employees,id'], [
            'broker_employee_id.required' => 'اختار الأخصائي',
        ]);
        $old = $r->broker_employee_id;
        if ((int) $old === (int) $data['broker_employee_id']) return $this->error('الطلب أصلاً عند هاد الأخصائي', 422);

        DB::transaction(function () use ($r, $data, $old, $request) {
            $r->update([
                'broker_employee_id' => $data['broker_employee_id'],
                'handed_over_at'     => now(),
                'handed_over_by'     => $request->user()->id,
                'specialist_stage'   => $r->specialist_stage ?: Lead::SPECIALIST_STAGES[0],
            ]);
            Svc::log($r, $old
                ? "تم نقل الطلب من الأخصائي {$this->name($old)} إلى {$this->name($data['broker_employee_id'])}"
                : "تم تسليم الطلب للأخصائي {$this->name($data['broker_employee_id'])}");
        });

        // الأدمن بيقدر يسلّم بدون إشعار (بيانات تجريبية)
        if ($request->boolean('silent') && $request->user()->isAdmin()) return $this->done($r, 'تم تسليم الطلب للأخصائي بدون إشعار');

        $lead = $r->lead;
        $code = $r->property?->property_code ? " على العقار {$r->property->property_code}" : '';
        $this->notify(fn() => NotificationLog::send(
            $data['broker_employee_id'],
            'طلب جديد مسلّم إلك',
            "تم تسليمك طلب المهتم {$lead->name} ({$lead->lead_code}){$code} مع كل تحديثاته.",
            'مهتم',
            "/my-requests?lead={$lead->id}"
        ));
        return $this->done($r, 'تم تسليم الطلب للأخصائي');
    }

    // PATCH /api/lead-requests/{id}/stage — مرحلة العميل بالرحلة (نفس المراحل للأوبريشن والأخصائي)
    public function stage(Request $request, int $id): JsonResponse
    {
        $r = LeadRequest::with('lead')->findOrFail($id);
        $data = $request->validate([
            'specialist_stage' => 'required|in:' . implode(',', Lead::SPECIALIST_STAGES),
            'agreed_amount'    => 'required_if:specialist_stage,حجز|nullable|numeric|min:0',
        ], ['agreed_amount.required_if' => 'اكتب المبلغ المتفق عليه']);
        if ($r->specialist_stage === $data['specialist_stage'] && $data['specialist_stage'] !== 'حجز') {
            return $this->error('الطلب أصلاً بهاي المرحلة', 422);
        }

        DB::transaction(function () use ($r, $data) {
            $r->update([
                'specialist_stage' => $data['specialist_stage'],
                'agreed_amount'    => $data['specialist_stage'] === 'حجز' ? $data['agreed_amount'] : $r->agreed_amount,
            ]);
            $level = Svc::followStage($r);
            Svc::log($r, ($r->broker_employee_id ? 'مرحلة الأخصائي' : 'مرحلة العميل') . ": {$data['specialist_stage']}" . ($data['specialist_stage'] === 'حجز'
                ? ' · المبلغ المتفق عليه ' . number_format((float) $data['agreed_amount']) . ' ريال' : '') . ($level ? " · درجة الاهتمام: {$level}" : ''));
        });

        if ($data['specialist_stage'] === 'حجز') {
            $lead = $r->lead;
            $this->notify(fn() => NotificationLog::sendToApprovers('finance', 'حجز جديد بحاجة لمتابعة',
                "المهتم {$lead->name} ({$lead->lead_code}) وصل لمرحلة حجز بمبلغ متفق عليه " .
                    number_format((float) $data['agreed_amount'], 2) . ' ريال.', 'حجز', "/leads?lead={$lead->id}"));
        }
        return $this->done($r, 'تم تحديث المرحلة ودرجة الاهتمام');
    }

    // PATCH /api/lead-requests/{id}/operation-status
    public function operationStatus(Request $request, int $id): JsonResponse
    {
        $r = LeadRequest::findOrFail($id);
        $data = $request->validate(['operation_status' => 'required|in:' . implode(',', Lead::OPERATION_STATUSES)]);
        if ($r->operation_status === $data['operation_status']) return $this->error('نفس الحالة الحالية', 422);
        $r->update($data);
        Svc::log($r, "حالة الأوبريشن: {$data['operation_status']}");
        return $this->done($r, 'تم تحديث حالة الأوبريشن');
    }

    // PATCH /api/lead-requests/{id}/operation-employee — نقل الطلب لموظف أوبريشن تاني، بأي وقت (حتى بعد التسليم أو الإغلاق).
    // للمدير بس. السجل ما بيتغير وكل تحديث بيضل باسم كاتبه، والعدّادات محفوظة لصاحبها (LeadRequest::creditSql)
    public function operationEmployee(Request $request, int $id): JsonResponse
    {
        $this->guardManager($request, 'تغيير الأوبريشن للمدير بس');
        $r = LeadRequest::findOrFail($id);
        $data = $request->validate(['operation_employee_id' => 'required|exists:employees,id'], [
            'operation_employee_id.required' => 'اختار موظف الأوبريشن',
        ]);
        $old = $r->operation_employee_id;
        if ((int) $old === (int) $data['operation_employee_id']) return $this->error('الطلب أصلاً عند هاد الموظف', 422);
        $r->update($data);
        Svc::log($r, $old
            ? "انتقل الطلب من الأوبريشن {$this->name($old)} إلى {$this->name($data['operation_employee_id'])}"
            : "تم تعيين الأوبريشن {$this->name($data['operation_employee_id'])}");
        return $this->done($r, 'تم نقل الطلب');
    }

    // DELETE /api/lead-requests/{id} — إلغاء طلب عقار انضاف غلط أو ما عاد مطلوب
    // بينشال من ملف المهتم (حذف ناعم: السجل بيضل محفوظ بالقاعدة) والعقار بينفك عن المهتم
    // لازم يضل للمهتم طلب واحد على الأقل — الطلب الأخير بيتسكّر بدل ما ينلغى
    public function destroy(Request $request, int $id): JsonResponse
    {
        $r = LeadRequest::with('lead', 'property:id,property_code,name')->findOrFail($id);
        $u = $request->user();
        $allowed = $u->isAdmin() || $u->hasPermission('leads', 'approve') || $u->hasPermission('leads', 'delete')
            || in_array($u->id, [$r->operation_employee_id, $r->broker_employee_id, $r->created_by], true);
        if (!$allowed) return $this->error('بس المدير أو المسؤول عن الطلب بيقدر يلغيه', 403);

        $data = $request->validate(['reason' => 'nullable|string|max:500']);
        $lead = $r->lead;
        if ($lead->requests()->count() <= 1) {
            return $this->error('هاد آخر طلب للمهتم — سكّره بدل ما تلغيه', 422);
        }

        $label = $r->property ? "{$r->property->name} ({$r->property->property_code})" : 'الطلب العام';
        DB::transaction(function () use ($r, $lead, $label, $data) {
            Svc::log($r, "تم إلغاء طلب {$label}" . (!empty($data['reason']) ? " · {$data['reason']}" : ''));
            if ($r->property_id) $lead->properties()->detach($r->property_id);
            $r->delete();
        });
        Svc::syncLead($lead->fresh());

        return $this->success(null, "تم إلغاء طلب {$label}");
    }

    private function guardManager(Request $request, string $msg = 'النقل الجماعي للمدير بس'): void
    {
        $u = $request->user();
        abort_unless($u->isAdmin() || $u->hasPermission('leads', 'approve'), 403, $msg);
    }

    // GET /api/lead-requests/transfer-options — مين عنده طلبات مفتوحة (كأوبريشن/أخصائي) ولمين ممكن ننقل
    public function transferOptions(Request $request): JsonResponse
    {
        $this->guardManager($request);
        $today = now(config('app.business_timezone'))->toDateString();
        $open  = LeadRequest::whereHas('lead')->where('request_status', '!=', 'مغلق');

        $count = fn(string $col) => (clone $open)->whereNotNull($col)
            ->selectRaw("$col as eid, count(*) as total, sum(case when follow_up_date < ? then 1 else 0 end) as overdue", [$today])
            ->groupBy($col)->get()->keyBy('eid');
        $op = $count('operation_employee_id');
        $sp = $count('broker_employee_id');

        $sources = Employee::withTrashed()->whereIn('id', $op->keys()->merge($sp->keys())->unique())
            ->orderBy('full_name')->get(['id', 'full_name', 'status', 'deleted_at'])
            ->map(fn($e) => [
                'id'        => $e->id,
                'full_name' => $e->full_name,
                'active'    => $e->status === 'نشط' && !$e->deleted_at,
                'operation' => ['total' => (int) ($op[$e->id]->total ?? 0), 'overdue' => (int) ($op[$e->id]->overdue ?? 0)],
                'specialist'=> ['total' => (int) ($sp[$e->id]->total ?? 0), 'overdue' => (int) ($sp[$e->id]->overdue ?? 0)],
            ]);

        return $this->success([
            'sources' => $sources,
            'targets' => Employee::active()->orderBy('full_name')->get(['id', 'full_name']),
        ]);
    }

    // POST /api/lead-requests/bulk-transfer — نقل كل الطلبات المفتوحة لموظف (مثلاً لما يستقيل) لموظف تاني
    // كل طلب بينكتب بسجله إنه انتقل، والمستلم بيوصله إشعار واحد بالعدد
    public function bulkTransfer(Request $request): JsonResponse
    {
        $this->guardManager($request);
        $data = $request->validate([
            'from_employee_id' => 'required|integer',
            'to_employee_id'   => 'required|exists:employees,id|different:from_employee_id',
            'roles'            => 'required|array|min:1',
            'roles.*'          => 'in:operation,specialist',
            'follow_up_date'   => 'nullable|date',
        ], [
            'to_employee_id.required'  => 'اختار الموظف المستلم',
            'to_employee_id.different' => 'المستلم لازم يكون غير الموظف الحالي',
            'roles.required'           => 'اختار أوبريشن أو أخصائي',
        ]);
        $from = (int) $data['from_employee_id'];
        $to   = (int) $data['to_employee_id'];
        $today = now(config('app.business_timezone'))->toDateString();
        $fromName = $this->name($from);
        $toName   = $this->name($to);

        $moved = ['operation' => 0, 'specialist' => 0];
        $leadIds = [];
        DB::transaction(function () use ($data, $from, $to, $today, $fromName, $toName, &$moved, &$leadIds) {
            foreach ($data['roles'] as $role) {
                $col = $role === 'operation' ? 'operation_employee_id' : 'broker_employee_id';
                $label = $role === 'operation' ? 'الأوبريشن' : 'الأخصائي';
                $rows = LeadRequest::whereHas('lead')->where('request_status', '!=', 'مغلق')->where($col, $from)->lockForUpdate()->get();
                foreach ($rows as $r) {
                    $changes = [$col => $to];
                    $note = "انتقل الطلب من {$label} {$fromName} إلى {$toName} (نقل جماعي)";
                    $f = $r->follow_up_date?->toDateString();
                    if (!empty($data['follow_up_date']) && (!$f || $f < $today)) {
                        $changes['follow_up_date'] = $data['follow_up_date'];
                        $note .= " · متابعة جديدة {$data['follow_up_date']}";
                    }
                    $r->update($changes);
                    Svc::log($r, $note);
                    $moved[$role]++;
                    $leadIds[$r->lead_id] = true;
                }
            }
        });

        $total = $moved['operation'] + $moved['specialist'];
        if (!$total) return $this->error('ما في طلبات مفتوحة عند هاد الموظف بالدور المختار', 422);

        foreach (Lead::whereIn('id', array_keys($leadIds))->get() as $lead) Svc::syncLead($lead);

        $parts = array_filter([
            $moved['operation'] ? "{$moved['operation']} كأوبريشن" : null,
            $moved['specialist'] ? "{$moved['specialist']} كأخصائي" : null,
        ]);
        $this->notify(fn() => NotificationLog::send(
            $to, 'انتقلتلك طلبات', "انتقلك {$total} طلب من {$fromName} (" . implode('، ', $parts) . ") مع كل سجلاتها — شوف طلباتي.", 'مهتم', '/my-requests'
        ));

        return $this->success(['moved' => $moved, 'total' => $total], "انتقل {$total} طلب من {$fromName} إلى {$toName}");
    }

    // قسمين بس من العقار: "معلومات العقار" و"التفاصيل". أي حقل تاني (المالك، العمولة، الصك، التراخيص، التقييم، التسويق) ممنوع ينضاف هون
    public const PROPERTY_DETAIL_FIELDS = [
        'id', 'property_code', 'name', 'total_area', 'total_area_text', 'price_category', 'location_category',
        'plot_number', 'plan_number', 'map_url', 'listed_price', 'price_per_meter', 'trial_publish_date', 'status',
        'rooms_count', 'bathrooms_count', 'halls_count', 'floors_count', 'building_age', 'parking', 'is_furnished', 'has_pool', 'has_garden',
        'has_elevator', 'rental_status', 'annual_income', 'street_width', 'direction', 'facade', 'latitude', 'longitude', 'description',
        'dimensions', 'unit_models', 'warranties', 'units_count', 'kitchen_type', 'street_width_2', 'rental_info', 'contract_duration', 'electricity_meters', 'payment_methods', 'nearby_places', 'available_documents',
    ];

    // GET /api/lead-requests/{id}/property — تفاصيل عقار الطلب (الأخصائي: طلباته بس، بيتأكد منها SpecialistScope)
    public function propertyDetails(Request $request, int $id): JsonResponse
    {
        $u = $request->user();
        abort_unless($u->isLimitedSpecialist() || \Illuminate\Support\Facades\Gate::allows('property.view'), 403, 'ليس لديك صلاحية لعرض العقار');
        $p = LeadRequest::findOrFail($id)->property()->first();
        if (!$p) return $this->error('الطلب مش مربوط بعقار', 404);

        $p->load(['propertyType:id,name', 'marketingType:id,name', 'usageType:id,name', 'city:id,name', 'neighborhood:id,name']);
        $named = fn($m) => $m ? ['name' => $m->name] : null;
        return $this->success($p->only(self::PROPERTY_DETAIL_FIELDS) + [
            'property_type' => $named($p->propertyType), 'marketing_type' => $named($p->marketingType), 'usage_type' => $named($p->usageType),
            'city' => $named($p->city), 'neighborhood' => $named($p->neighborhood),
        ]);
    }

    // PATCH /api/lead-requests/{id}/status — إغلاق / إعادة فتح الطلب
    public function status(Request $request, int $id): JsonResponse
    {
        $r = LeadRequest::findOrFail($id);
        $data = $request->validate([
            'request_status' => 'required|in:مفتوح,مغلق',
            'reason'         => 'nullable|string|max:500',
        ]);
        if ($r->request_status === $data['request_status']) return $this->error('الطلب أصلاً ' . $data['request_status'], 422);
        $closing = $data['request_status'] === 'مغلق';
        $r->update(['request_status' => $data['request_status'], 'closed_at' => $closing ? now() : null]);
        Svc::log($r, ($closing ? 'تم إغلاق الطلب' : 'تم إعادة فتح الطلب') . (!empty($data['reason']) ? " · {$data['reason']}" : ''));
        return $this->done($r, $closing ? 'تم إغلاق الطلب' : 'تم إعادة فتح الطلب');
    }
}
