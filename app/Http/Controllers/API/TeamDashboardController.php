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
        $by = fn($q, string $col) => $q->whereNotNull($col)->selectRaw("$col as eid, count(*) as c")->groupBy($col)->pluck('c', 'eid');

        // ── الأوبريشن: الطلبات اللي لسا عندهم (ما انسلمت لأخصائي)
        $opOpen     = $by($open()->whereNull('broker_employee_id'), 'operation_employee_id');
        $opToday    = $by($open()->whereNull('broker_employee_id')->whereDate('follow_up_date', $today), 'operation_employee_id');
        $opOverdue  = $by($open()->whereNull('broker_employee_id')->whereDate('follow_up_date', '<', $today), 'operation_employee_id');
        $opNoFollow = $by($open()->whereNull('broker_employee_id')->whereNull('follow_up_date'), 'operation_employee_id');
        $opNew      = $by($req()->whereBetween('created_at', $range), 'operation_employee_id');
        $opHanded   = $by($req()->whereBetween('handed_over_at', $range), 'operation_employee_id');
        $opClosed   = $by($req()->whereNull('broker_employee_id')->where('request_status', 'مغلق')->whereBetween('closed_at', $range), 'operation_employee_id');
        $opStatus   = $open()->whereNull('broker_employee_id')->whereNotNull('operation_employee_id')
            ->selectRaw('operation_employee_id as eid, operation_status as s, count(*) as c')
            ->groupBy('operation_employee_id', 'operation_status')->get()->groupBy('eid');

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
        $spBooked   = $open()->whereNotNull('broker_employee_id')->where('specialist_stage', 'حجز')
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
            ->merge($opOpen->keys())->merge($opNew->keys())->unique()->filter();
        $spIds = SpecialistPropertyTypeAssignment::pluck('employee_id')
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
                'statuses'    => collect(Lead::OPERATION_STATUSES)->mapWithKeys(fn($s) => [$s => (int) ($opStatus->get($id, collect())->firstWhere('s', $s)->c ?? 0)]),
            ] + $activity($id);
        })->filter(fn($e) => $e['active'] || $e['open'] || $e['new'])->sortByDesc('open')->values();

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
            'booked'    => $open()->where('specialist_stage', 'حجز')->count(),
            'updates'   => LeadRequestUpdate::where('type', 'note')->whereBetween('created_at', $range)->count(),
        ];

        return $this->success(compact('from', 'to', 'today', 'totals', 'operation', 'specialist'));
    }

    private function date($v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }
}
