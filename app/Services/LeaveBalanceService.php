<?php

namespace App\Services;

use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * رصيد الإجازات محسوب (مش مخزّن):
 *  - الاستحقاق من إعدادات نوع الإجازة. إذا النوع "بالتناسب" والموظف تعاقد خلال السنة:
 *      الأيام = 31/12 − تاريخ التعاقد ،  الاستحقاق = (الرصيد ÷ 365) × الأيام  (مقرّب لأقرب نص يوم)
 *  - المستخدم = أيام العمل (بدون العطلة الأسبوعية) من الطلبات المعتمدة بالسنة.
 *  - نوع ممكن "ينخصم من رصيد" نوع تاني (مثلاً العارضة من السنوية).
 */
class LeaveBalanceService
{
    public const UNLIMITED = 999;
    private const WEEKDAYS = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    private static ?array $weekend = null;

    public static function weekend(): array
    {
        return self::$weekend ??= array_map('intval', AttendanceSetting::current()->weekendDays());
    }

    /** أيام العمل بين تاريخين (بدون العطلة الأسبوعية) */
    public static function workingDates(Carbon $from, Carbon $to): array
    {
        $dates = [];
        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            if (!in_array($d->dayOfWeek, self::weekend(), true)) $dates[] = $d->copy();
        }
        return $dates;
    }

    public static function countWorkingDays(string $from, string $to): int
    {
        $n = count(self::workingDates(Carbon::parse($from), Carbon::parse($to)));
        return max(1, $n);   // طلب على يوم عطلة بس بينحسب يوم واحد بدل صفر
    }

    /** الاستحقاق لنوع معيّن */
    public static function entitlement(Employee $e, LeaveType $t, int $year): array
    {
        if ((int) $t->total_days >= self::UNLIMITED) {
            return ['days' => null, 'unlimited' => true, 'prorated' => false, 'explain' => null];
        }
        $base = (float) $t->total_days;
        if (!$t->prorate || !$e->hire_date) {
            return ['days' => $base, 'unlimited' => false, 'prorated' => false, 'explain' => null];
        }

        $hire  = Carbon::parse($e->hire_date)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->startOfDay();
        if ($hire->year < $year) {
            return ['days' => $base, 'unlimited' => false, 'prorated' => false, 'explain' => null];
        }
        if ($hire->gt($yearEnd)) {
            return ['days' => 0.0, 'unlimited' => false, 'prorated' => true, 'explain' => 'تاريخ الالتحاق بعد هالسنة'];
        }

        $daysInService = (int) $hire->diffInDays($yearEnd);
        $raw  = $base / 365 * $daysInService;
        $days = round($raw * 2) / 2;
        $fmt  = fn ($n) => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        return [
            'days' => $days, 'unlimited' => false, 'prorated' => true,
            'explain' => "من تاريخ الالتحاق {$hire->format('d/m/Y')} لآخر السنة = {$daysInService} يوم × ({$fmt($base)} ÷ 365) = {$fmt(round($raw, 2))} ≈ {$fmt($days)} يوم",
        ];
    }

    /** أنواع الرصيد (الأنواع اللي إلها رصيد مستقل — مش منخصمة من نوع تاني) */
    public static function balanceTypes(): Collection
    {
        return LeaveType::active()->whereNull('deduct_from_type_id')->orderBy('id')->get();
    }

    /**
     * رصيد موظف لسنة: قائمة بكل نوع رصيد مع الأيام المسجلة بتواريخها
     * @param Collection|null $requests  طلبات معتمدة محمّلة مسبقاً (للأداء بصفحة كل الموظفين)
     */
    public static function forEmployee(Employee $e, int $year, ?Collection $types = null, ?Collection $requests = null): array
    {
        $types ??= self::balanceTypes();
        $allTypes = LeaveType::withTrashed()->get()->keyBy('id');
        $yStart = Carbon::create($year, 1, 1);
        $yEnd   = Carbon::create($year, 12, 31);

        $requests ??= LeaveRequest::where('employee_id', $e->id)
            ->where('final_status', 'معتمدة')
            ->whereDate('from_date', '<=', $yEnd)->whereDate('to_date', '>=', $yStart)
            ->orderBy('from_date')->get();

        // الأيام المسجلة مجمّعة حسب نوع الرصيد
        $daysByType = [];
        foreach ($requests as $r) {
            $reqType = $allTypes[$r->leave_type_id] ?? null;
            $balanceTypeId = $reqType?->deduct_from_type_id ?: $r->leave_type_id;
            $from = Carbon::parse($r->from_date)->max($yStart);
            $to   = Carbon::parse($r->to_date)->min($yEnd);
            $dates = self::workingDates($from, $to);
            // طلب على يوم عطلة بس (مثلاً جمعة) بينحسب يوم واحد — نفس calcDays
            if (!$dates && $from->lte($to)) $dates = [$from->copy()->startOfDay()];
            foreach ($dates as $d) {
                $daysByType[$balanceTypeId][] = [
                    'date'           => $d->toDateString(),
                    'weekday'        => self::WEEKDAYS[$d->dayOfWeek],
                    'type'           => $reqType?->name,
                    'request_number' => $r->request_number,
                ];
            }
        }

        return $types->map(function (LeaveType $t) use ($e, $year, $daysByType, $allTypes) {
            $ent  = self::entitlement($e, $t, $year);
            $days = $daysByType[$t->id] ?? [];
            $used = count($days);
            $total = $ent['unlimited'] ? self::UNLIMITED : $ent['days'];
            $remaining = $ent['unlimited'] ? self::UNLIMITED : max(0, $total - $used);
            $pct = (!$ent['unlimited'] && $total > 0) ? round($used / $total * 100, 1) : 0;

            return [
                'leave_type_id'  => $t->id,
                'type'           => $t->name,
                'includes'       => $allTypes->where('deduct_from_type_id', $t->id)->pluck('name')->values(),
                'unlimited'      => $ent['unlimited'],
                'total_days'     => $ent['unlimited'] ? '∞' : $total,
                'used_days'      => $used,
                'remaining_days' => $ent['unlimited'] ? '∞' : $remaining,
                'over_by'        => (!$ent['unlimited'] && $used > $total) ? $used - $total : 0,
                'usage_pct'      => $pct,
                'is_low'         => !$ent['unlimited'] && $pct >= 70,
                'prorated'       => $ent['prorated'],
                'explain'        => $ent['explain'],
                'days'           => $days,
            ];
        })->values()->all();
    }

    /** المتبقي لنوع طلب معيّن (يتبع "ينخصم من") — null = بدون حد */
    public static function remainingFor(Employee $e, int $leaveTypeId, int $year): ?float
    {
        $type = LeaveType::find($leaveTypeId);
        if (!$type) return null;
        $balanceTypeId = $type->deduct_from_type_id ?: $type->id;
        $row = collect(self::forEmployee($e, $year, LeaveType::whereKey($balanceTypeId)->get()))->first();
        if (!$row || $row['unlimited']) return null;
        return (float) $row['remaining_days'];
    }
}
