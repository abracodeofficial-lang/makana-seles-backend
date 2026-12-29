<?php

namespace App\Http\Controllers\API;

use App\Models\{Employee, Lead, LeadRequest, LeadRequestUpdate, OperationPropertyTypeAssignment, SpecialistPropertyTypeAssignment, Visit};
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// GET /api/team-dashboard?from=Y-m-d&to=Y-m-d — ملخص أداء كل موظف أوبريشن وأخصائي (للمدير)
class TeamDashboardController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        abort_unless($u->isAdmin() || $u->hasPermission('leads', 'approve'), 403, 'هاي الصفحة للمدير بس');

        $tz    = config('app.business_timezone') ?: config('app.timezone');
        $today = now($tz)->toDateString();
        $from  = $this->date($request->query('from')) ?? now($tz)->startOfMonth()->toDateString();
        $to    = $this->date($request->query('to'))   ?? $today;
        if ($from > $to) [$from, $to] = [$to, $from];
        $range = [
            Carbon::parse($from, $tz)->startOfDay()->setTimezone(config('app.timezone')),
            Carbon::parse($to, $tz)->endOfDay()->setTimezone(config('app.timezone')),
        ];

        $req  = fn() => LeadRequest::query()->whereHas('lead');
        $open = fn() => $req()->where('request_status', '!=', 'مغلق');
        // عدّ مجمّع حسب عمود الموظف: [employee_id => count]
        $by = fn($q, string $col) => $q->whereRaw("$col is not null")->selectRaw("$col as eid, count(*) as c")->groupByRaw($col)->pluck('c', 'eid');

        // ── الأوبريشن: الطلبات اللي لسا عندهم (ما انسلمت لأخصائي)
        $opOpen     = $by($open()->whereNull('broker_employee_id'), 'operation_employee_id');
        $opToday    = $by($open()->whereNull('broker_employee_id')->whereDate('follow_up_date', $today), 'operation_employee_id');
        $opOverdue  = $by($open()->whereNull('broker_employee_id')->whereDate('follow_up_date', '<', $today), 'operation_employee_id');
        $opNoFollow = $by($open()->whereNull('broker_employee_id')->whereNull('follow_up_date'), 'operation_employee_id');
        $opNew      = $by($req()->whereBetween('created_at', $range), LeadRequest::creditSql('new'));
        $opHanded   = $by($req()->whereBetween('handed_over_at', $range), LeadRequest::creditSql('handed'));
        $opClosed   = $by($req()->whereNull('broker_employee_id')->where('request_status', 'مغلق')->whereBetween('closed_at', $range), LeadRequest::creditSql('closed'));
        $opStatus   = $open()->whereNull('broker_employee_id')->whereNotNull('operation_employee_id')
            ->selectRaw('operation_employee_id as eid, specialist_stage as s, count(*) as c')
            ->groupBy('operation_employee_id', 'specialist_stage')->get()->groupBy('eid');

        // ── الأخصائي
        $spOpen     = $by($open(), 'broker_employee_id');
        $spToday    = $by($open()->whereDate('follow_up_date', $today), 'broker_employee_id');
        $spOverdue  = $by($open()->whereDate('follow_up_date', '<', $today), 'broker_employee_id');
        $spNoFollow = $by($open()->whereNull('follow_up_date'), 'broker_employee_id');
        $spReceived = $by($req()->whereBetween('handed_over_at', $range), 'broker_employee_id');
        $spClosed   = $by($req()->where('request_status', 'مغلق')->whereBetween('closed_at', $range), 'broker_employee_id');
        $spStages   = $open()->whereNotNull('broker_employee_id')
            ->selectRaw('broker_employee_id as eid, specialist_stage as s, count(*) as c')
            ->groupBy('broker_employee_id', 'specialist_stage')->get()->groupBy('eid');
        $spBooked   = $open()->whereNotNull('broker_employee_id')->whereIn('specialist_stage', Lead::DEAL_STAGES)
            ->selectRaw('broker_employee_id as eid, count(*) as c, coalesce(sum(agreed_amount),0) as amount')
            ->groupBy('broker_employee_id')->get()->keyBy('eid');
        $spVisits   = Visit::whereBetween('visit_date', [$from, $to])->whereNotNull('assigned_employee_id')
            ->selectRaw('assigned_employee_id as eid, count(*) as c')->groupBy('assigned_employee_id')->pluck('c', 'eid');

        // ── النشاط: التحديثات المكتوبة بالفترة (ملاحظات بس، مش سطور النظام) + آخر نشاط
        $notes = LeadRequestUpdate::where('type', 'note')->whereBetween('created_at', $range)->whereNotNull('employee_id')
            ->selectRaw('employee_id as eid, channel, count(*) as c')->groupBy('employee_id', 'channel')->get()->groupBy('eid');
        $last  = LeadRequestUpdate::where('type', 'note')->whereNotNull('employee_id')
            ->selectRaw('employee_id as eid, max(created_at) as at')->groupBy('employee_id')->pluck('at', 'eid');

        $activity = function ($id) use ($notes, $last) {
            $rows = $notes->get($id, collect());
            return [
                'updates'       => (int) $rows->sum('c'),
                'by_channel'    => $rows->mapWithKeys(fn($r) => [$r->channel ?: 'أخرى' => (int) $r->c]),
                'last_activity' => isset($last[$id]) ? Carbon::parse($last[$id])->toIso8601String() : null,
            ];
        };
        $n = fn($m, $id) => (int) ($m[$id] ?? 0);

        // مين بيظهر: المخصّصين بالإعدادات + أي حدا عنده طلبات
        $opIds = OperationPropertyTypeAssignment::pluck('employee_id')
            ->merge($opOpen->keys())->merge($opNew->keys())->merge($opHanded->keys())->merge($opClosed->keys())->unique()->filter();
        $spIds = SpecialistPropertyTypeAssignment::pluck('employee_id')
            ->merge(Employee::where('is_specialist', true)->pluck('id'))
            ->merge($spOpen->keys())->merge($spReceived->keys())->unique()->filter();
        $people = Employee::withTrashed()->whereIn('id', $opIds->merge($spIds)->unique())
            ->get(['id', 'full_name', 'job_title', 'status', 'deleted_at'])->keyBy('id');
        $person = fn($id) => [
            'id'        => (int) $id,
            'full_name' => $people[$id]->full_name ?? '—',
            'job_title' => $people[$id]->job_title ?? null,
            'active'    => isset($people[$id]) && $people[$id]->status === 'نشط' && !$people[$id]->deleted_at,
        ];

        $operation = $opIds->map(function ($id) use ($person, $n, $activity, $opOpen, $opToday, $opOverdue, $opNoFollow, $opNew, $opHanded, $opClosed, $opStatus) {
            $new = $n($opNew, $id); $handed = $n($opHanded, $id);
            return $person($id) + [
                'open'        => $n($opOpen, $id),
                'today'       => $n($opToday, $id),
                'overdue'     => $n($opOverdue, $id),
                'no_followup' => $n($opNoFollow, $id),
                'new'         => $new,
                'handed'      => $handed,
                'closed'      => $n($opClosed, $id),
                'handover_rate' => $new ? round($handed * 100 / $new) : null,
                'statuses'    => collect(Lead::SPECIALIST_STAGES)->mapWithKeys(fn($s) => [$s => (int) $opStatus->get($id, collect())
                    ->filter(fn($x) => ($x->s ?: Lead::SPECIALIST_STAGES[0]) === $s)->sum('c')]),
            ] + $activity($id);
        })->filter(fn($e) => $e['active'] || $e['open'] || $e['new'] || $e['handed'] || $e['closed'])->sortByDesc('open')->values();

        $specialist = $spIds->map(function ($id) use ($person, $n, $activity, $spOpen, $spToday, $spOverdue, $spNoFollow, $spReceived, $spClosed, $spStages, $spBooked, $spVisits) {
            return $person($id) + [
                'open'        => $n($spOpen, $id),
                'today'       => $n($spToday, $id),
                'overdue'     => $n($spOverdue, $id),
                'no_followup' => $n($spNoFollow, $id),
                'received'    => $n($spReceived, $id),
                'closed'      => $n($spClosed, $id),
                'visits'      => $n($spVisits, $id),
                'booked'      => (int) ($spBooked[$id]->c ?? 0),
                'booked_amount' => (float) ($spBooked[$id]->amount ?? 0),
                'stages'      => collect(Lead::SPECIALIST_STAGES)->mapWithKeys(fn($s) => [$s => (int) ($spStages->get($id, collect())->firstWhere('s', $s)->c ?? 0)]),
            ] + $activity($id);
        })->filter(fn($e) => $e['active'] || $e['open'] || $e['received'])->sortByDesc('open')->values();

        $totals = [
            'open'      => $open()->count(),
            'with_op'   => $open()->whereNull('broker_employee_id')->count(),
            'with_sp'   => $open()->whereNotNull('broker_employee_id')->count(),
            'today'     => $open()->whereDate('follow_up_date', $today)->count(),
            'overdue'   => $open()->whereDate('follow_up_date', '<', $today)->count(),
            'new'       => $req()->whereBetween('created_at', $range)->count(),
            'handed'    => $req()->whereBetween('handed_over_at', $range)->count(),
            'closed'    => $req()->where('request_status', 'مغلق')->whereBetween('closed_at', $range)->count(),
            'booked'    => $open()->whereIn('specialist_stage', Lead::DEAL_STAGES)->count(),
            'updates'   => LeadRequestUpdate::where('type', 'note')->whereBetween('created_at', $range)->count(),
        ];

        return $this->success(compact('from', 'to', 'today', 'totals', 'operation', 'specialist'));
    }

    // GET /api/team-dashboard/employee/{id}?from=&to= — صفحة الموظف: ملخصه وطلباته ونشاطه وزياراته وحضوره وحركاته بالنظام
    public function employee(Request $request, int $id): JsonResponse
    {
        $u = $request->user();
        abort_unless($u->isAdmin() || $u->hasPermission('leads', 'approve') || (int) $u->id === $id, 403, 'ما عندك صلاحية تشوف صفحة هاد الموظف');

        $emp   = Employee::withTrashed()->with('department:id,name')->findOrFail($id);
        $tz    = config('app.business_timezone') ?: config('app.timezone');
        $today = now($tz)->toDateString();
        $from  = $this->date($request->query('from')) ?? now($tz)->startOfMonth()->toDateString();
        $to    = $this->date($request->query('to'))   ?? $today;
        if ($from > $to) [$from, $to] = [$to, $from];
        $range = [
            Carbon::parse($from, $tz)->startOfDay()->setTimezone(config('app.timezone')),
            Carbon::parse($to, $tz)->endOfDay()->setTimezone(config('app.timezone')),
        ];

        $req  = fn() => LeadRequest::query()->whereHas('lead');
        $open = fn() => $req()->where('request_status', '!=', 'مغلق');
        $opQ  = fn() => $open()->where('operation_employee_id', $id)->whereNull('broker_employee_id');
        $spQ  = fn() => $open()->where('broker_employee_id', $id);

        $operation = [
            'open'        => $opQ()->count(),
            'today'       => $opQ()->whereDate('follow_up_date', $today)->count(),
            'overdue'     => $opQ()->whereDate('follow_up_date', '<', $today)->count(),
            'no_followup' => $opQ()->whereNull('follow_up_date')->count(),
            'new'         => $req()->whereRaw(LeadRequest::creditSql('new') . ' = ?', [$id])->whereBetween('created_at', $range)->count(),
            'handed'      => $req()->whereRaw(LeadRequest::creditSql('handed') . ' = ?', [$id])->whereBetween('handed_over_at', $range)->count(),
            // كل المهتمين المفتوحين باسمه (حتى اللي سلّمهم) والملاك المسؤول عنهم
            'active_leads'  => Lead::where('operation_employee_id', $id)->where('request_status', 'مفتوح')->count(),
            'active_owners' => \App\Models\Owner::where('sales_employee_owners_id', $id)->count(),
            'closed'      => $req()->whereRaw(LeadRequest::creditSql('closed') . ' = ?', [$id])->whereNull('broker_employee_id')->where('request_status', 'مغلق')->whereBetween('closed_at', $range)->count(),
        ];
        $specialist = [
            'open'        => $spQ()->count(),
            'today'       => $spQ()->whereDate('follow_up_date', $today)->count(),
            'overdue'     => $spQ()->whereDate('follow_up_date', '<', $today)->count(),
            'no_followup' => $spQ()->whereNull('follow_up_date')->count(),
            'received'    => $req()->where('broker_employee_id', $id)->whereBetween('handed_over_at', $range)->count(),
            'closed'      => $req()->where('broker_employee_id', $id)->where('request_status', 'مغلق')->whereBetween('closed_at', $range)->count(),
            'booked'      => $spQ()->whereIn('specialist_stage', Lead::DEAL_STAGES)->count(),
            'booked_amount' => (float) $spQ()->whereIn('specialist_stage', Lead::DEAL_STAGES)->sum('agreed_amount'),
            'stages'      => collect(Lead::SPECIALIST_STAGES)->mapWithKeys(fn($s) => [$s => $spQ()->where('specialist_stage', $s)->count()]),
        ];
        $isOp = OperationPropertyTypeAssignment::where('employee_id', $id)->exists() || $req()->where(fn($w) => $w->where('operation_employee_id', $id)->orWhere('credit_new_op', $id))->exists();
        $isSp = $emp->is_specialist || SpecialistPropertyTypeAssignment::where('employee_id', $id)->exists() || $req()->where('broker_employee_id', $id)->exists();

        // اللي اشتغل عليها وانتقلت لغيره بتبين للمدير بس (الموظف ما عاد إله وصول عليها)
        $seesMoved = $isOp && ($u->isAdmin() || $u->hasPermission('leads', 'approve'));
        $his = fn($w) => $w->where('operation_employee_id', $id)->orWhere('broker_employee_id', $id)
            ->when($seesMoved, fn($x) => $x->orWhere(fn($m) => $m->workedBefore($id)));
        // طلباته: المفتوحة أول (حسب موعد المتابعة) وبعدين المغلقة
        $lastNotes = LeadRequestUpdate::where('type', 'note')
            ->whereIn('lead_request_id', $req()->where($his)->select('id'))
            ->orderByDesc('created_at')->orderByDesc('id')->get(['lead_request_id', 'body', 'channel', 'created_at', 'employee_id'])
            ->unique('lead_request_id')->keyBy('lead_request_id');
        $requests = $req()->where($his)
            ->with(['lead:id,lead_code,name,phone', 'property:id,property_code,name',
                    'operationEmployee:id,full_name', 'brokerEmployee:id,full_name'])
            ->orderByRaw("CASE WHEN request_status = 'مغلق' THEN 1 ELSE 0 END")
            ->orderByRaw('follow_up_date IS NULL')->orderBy('follow_up_date')->orderByDesc('updated_at')
            ->limit(500)->get()
            ->map(fn(LeadRequest $r) => [
                'id'           => $r->id,
                'lead'         => $r->lead,
                'property'     => $r->property,
                'role'         => (int) $r->broker_employee_id === $id ? 'specialist'
                    : ((int) $r->operation_employee_id !== $id ? 'moved' : ($r->broker_employee_id ? 'handed' : 'operation')),
                'operation'    => $r->operationEmployee?->short_name,
                'specialist'   => $r->brokerEmployee?->short_name,
                'request_status'   => $r->request_status,
                'operation_status' => $r->operation_status,
                'specialist_stage' => $r->specialist_stage,
                'agreed_amount'    => $r->agreed_amount,
                'follow_up_date'   => $r->follow_up_date?->toDateString(),
                'handed_over_at'   => $r->handed_over_at?->toIso8601String(),
                'last_note'        => ($n = $lastNotes->get($r->id)) ? ['body' => $n->body, 'channel' => $n->channel, 'at' => $n->created_at->toIso8601String(), 'mine' => (int) $n->employee_id === $id] : null,
            ]);

        // سجل نشاطه بالفترة: كل سطر كتبه أو عمله على الطلبات
        $timeline = LeadRequestUpdate::where('employee_id', $id)->whereBetween('created_at', $range)
            ->with(['request:id,lead_id,property_id', 'request.lead:id,lead_code,name', 'request.property:id,property_code'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(400)
            ->get(['id', 'lead_request_id', 'type', 'channel', 'body', 'next_follow_up_date', 'created_at', 'edited_at'])
            ->map(fn($x) => [
                'id' => $x->id, 'type' => $x->type, 'channel' => $x->channel, 'body' => $x->body,
                'next_follow_up_date' => $x->next_follow_up_date?->toDateString(),
                'at' => $x->created_at->toIso8601String(), 'edited' => (bool) $x->edited_at,
                'lead' => $x->request?->lead, 'property' => $x->request?->property,
            ]);

        // نشاط كل يوم بالفترة (تحديثات مكتوبة)
        $daily = LeadRequestUpdate::where('employee_id', $id)->where('type', 'note')->whereBetween('created_at', $range)
            ->pluck('created_at')->groupBy(fn($d) => Carbon::parse($d)->setTimezone($tz)->toDateString())->map->count();
        $days = [];
        for ($d = Carbon::parse($from); $d->toDateString() <= $to; $d->addDay()) {
            $days[] = ['date' => $d->toDateString(), 'count' => (int) ($daily[$d->toDateString()] ?? 0)];
        }
        $channels = LeadRequestUpdate::where('employee_id', $id)->where('type', 'note')->whereBetween('created_at', $range)
            ->selectRaw('channel, count(*) as c')->groupBy('channel')->pluck('c', 'channel');
        $last = LeadRequestUpdate::where('employee_id', $id)->where('type', 'note')->max('created_at');

        $visits = Visit::where('assigned_employee_id', $id)->whereBetween('visit_date', [$from, $to])
            ->with(['lead:id,lead_code,name,phone', 'property:id,property_code,name'])
            ->orderByDesc('visit_date')->orderByDesc('visit_time')->limit(200)
            ->get(['id', 'visit_code', 'lead_id', 'property_id', 'visit_date', 'visit_time', 'status', 'location', 'notes']);

        $att = \App\Models\Attendance::where('employee_id', $id)->whereBetween('date', [$from, $to])->orderByDesc('date')
            ->get(['date', 'check_in', 'check_out', 'worked_hours', 'status', 'late_minutes', 'daily_update', 'source']);
        $attendance = [
            'days'      => $att->whereNotNull('check_in')->count(),
            'late'      => $att->where('status', 'متأخر')->count(),
            'absent'    => $att->where('status', 'غياب')->count(),
            'leave'     => $att->where('status', 'إجازة')->count(),
            'late_minutes' => (int) $att->sum('late_minutes'),
            'hours'     => round((float) $att->sum('worked_hours'), 1),
            'rows'      => $att->map(fn($a) => [
                'date' => $a->date?->toDateString(), 'check_in' => $a->check_in, 'check_out' => $a->check_out,
                'worked_hours' => $a->worked_hours, 'status' => $a->status, 'late_minutes' => (int) $a->late_minutes,
                'daily_update' => $a->daily_update, 'source' => $a->source,
            ])->values(),
        ];

        // حركاته بالنظام (سجل التدقيق): شو أضاف وعدّل وحذف
        // (تحديثات الطلبات مش هون — هي بسجل النشاط)
        $audit = \App\Models\AuditLog::where('employee_id', $id)->whereBetween('created_at', $range)
            ->whereNotIn('subject_type', ['LeadRequestUpdate', 'LeadRequestUpdateRevision'])
            ->orderByDesc('created_at')->limit(300)->get(['id', 'action', 'subject_type', 'subject_id', 'subject_label', 'changes', 'created_at'])
            ->map(fn($a) => [
                'id' => $a->id, 'action' => $a->action, 'subject' => class_basename((string) $a->subject_type),
                'subject_id' => $a->subject_id, 'label' => $a->subject_label,
                // للتعديل: الحقل وقيمته القديمة والجديدة، للإضافة والحذف: أسماء الحقول بس
                'fields' => collect(is_array($a->changes) ? $a->changes : [])->take(6)->map(fn($c) => is_array($c)
                    ? ['label' => $c['label'] ?? $c['field'] ?? '', 'old' => $a->action === 'updated' ? ($c['old'] ?? null) : null, 'new' => $a->action === 'updated' ? ($c['new'] ?? null) : null]
                    : ['label' => (string) $c, 'old' => null, 'new' => null])->values(),
                'at' => Carbon::parse($a->created_at)->toIso8601String(),
            ]);

        return $this->success([
            'from' => $from, 'to' => $to, 'today' => $today,
            'employee' => [
                'id' => $emp->id, 'full_name' => $emp->full_name, 'job_title' => $emp->job_title,
                'department' => $emp->department?->name, 'phone' => $emp->phone, 'status' => $emp->status,
                'active' => $emp->status === 'نشط' && !$emp->deleted_at,
                'is_operation' => $isOp, 'is_specialist' => $isSp,
                'op_types' => OperationPropertyTypeAssignment::where('employee_id', $id)->with('propertyType:id,name')->get()->pluck('propertyType.name')->filter()->values(),
                'sp_types' => SpecialistPropertyTypeAssignment::where('employee_id', $id)->with('propertyType:id,name')->get()->pluck('propertyType.name')->filter()->values(),
                'last_activity' => $last ? Carbon::parse($last)->toIso8601String() : null,
            ],
            'operation' => $operation, 'specialist' => $specialist,
            'activity' => ['updates' => (int) $channels->sum(), 'by_channel' => $channels, 'daily' => $days],
            'requests' => $requests, 'timeline' => $timeline, 'visits' => $visits,
            'attendance' => $attendance, 'audit' => $audit,
        ]);
    }

    private function date($v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }
}
