<?php

namespace App\Services;

use App\Models\{Employee, LeadRequest, NotificationLog};
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

// أتمتة المتابعة: مين عنده متابعات اليوم/متأخرة، وأي طلبات متأخرة أكتر من X يوم (للمدير)
// صاحب الطلب = الأخصائي إذا انسلّم، وإلا الأوبريشن
class LeadFollowupDigest
{
    public const URL = '/my-requests';

    public static function today(): Carbon
    {
        return now(config('app.business_timezone'))->startOfDay();
    }

    // الطلبات المفتوحة اللي متابعتها اليوم أو قبل
    private static function dueRequests(): Collection
    {
        $today = self::today()->toDateString();
        return LeadRequest::query()
            ->whereHas('lead')
            ->where('request_status', '!=', 'مغلق')
            ->whereNotNull('follow_up_date')
            ->whereDate('follow_up_date', '<=', $today)
            ->get(['id', 'follow_up_date', 'broker_employee_id', 'operation_employee_id'])
            ->map(function ($r) use ($today) {
                $r->owner_id = $r->broker_employee_id ?: $r->operation_employee_id;
                // من نص التاريخ نفسه، حتى ما يلعب فرق التوقيت (UTC مقابل الرياض) بعدد الأيام
                $r->overdue_days = (int) Carbon::parse($r->follow_up_date->toDateString(), 'UTC')
                    ->diffInDays(Carbon::parse($today, 'UTC'), false);
                if ($r->overdue_days < 0) $r->overdue_days = 0;
                return $r;
            })
            ->filter(fn($r) => $r->owner_id);
    }

    public static function managers(): Collection
    {
        return Employee::active()->get()
            ->filter(fn($e) => $e->isAdmin() || $e->hasPermission('leads', 'approve'))
            ->values();
    }

    // شو رح ينبعت (بدون إرسال) — للمعاينة بالإعدادات وللأمر المجدول
    public static function plan(int $overdueDays): array
    {
        $due   = self::dueRequests();
        $names = Employee::active()->whereIn('id', $due->pluck('owner_id')->unique())->get()->pluck('short_name', 'id');

        $employees = $due->groupBy('owner_id')
            ->filter(fn($rows, $id) => isset($names[$id])) // الموظف مستقيل/موقوف → ما بيوصله
            ->map(fn($rows, $id) => [
                'employee_id' => (int) $id,
                'name'        => $names[$id],
                'due_today'   => $rows->where('overdue_days', 0)->count(),
                'overdue'     => $rows->where('overdue_days', '>', 0)->count(),
            ])
            ->sortByDesc(fn($e) => $e['due_today'] + $e['overdue'])->values();

        $late = $due->filter(fn($r) => $r->overdue_days > $overdueDays);
        $allNames = Employee::withTrashed()->whereIn('id', $late->pluck('owner_id')->unique())->get()->pluck('short_name', 'id');
        $lateBy = $late->groupBy('owner_id')
            ->map(fn($rows, $id) => ['name' => $allNames[$id] ?? '—', 'count' => $rows->count()])
            ->sortByDesc('count')->values();

        return [
            'date'      => self::today()->toDateString(),
            'employees' => $employees->all(),
            'alert'     => ['overdue_days' => $overdueDays, 'count' => $late->count(), 'by_employee' => $lateBy->all()],
            'managers'  => self::managers()->map(fn($e) => ['id' => $e->id, 'name' => $e->short_name])->all(),
        ];
    }

    public static function digestText(array $e): string
    {
        $parts = [];
        if ($e['due_today']) $parts[] = "مستحقة اليوم: {$e['due_today']}";
        if ($e['overdue'])   $parts[] = "متأخرة: {$e['overdue']}";
        return implode(' — ', $parts) . ' — افتح "لوحتي" وحدّثها';
    }

    public static function alertText(array $alert): string
    {
        $top = collect($alert['by_employee'])->take(5)->map(fn($x) => "{$x['name']} ({$x['count']})")->implode('، ');
        return "{$alert['count']} طلب متابعته متأخرة أكتر من {$alert['overdue_days']} أيام — {$top}";
    }

    // ملخص كل موظف بمتابعاته (إذا عنده شي)؛ $only = موظف واحد (للتجربة)
    public static function sendDigests(array $plan, ?int $only = null): int
    {
        $sent = 0;
        foreach ($plan['employees'] as $e) {
            if ($only && $e['employee_id'] !== $only) continue;
            NotificationLog::send($e['employee_id'], 'متابعاتك اليوم', self::digestText($e), 'معلومة', self::URL);
            $sent++;
        }
        return $sent;
    }

    // ملخص المتأخر للمدراء (إذا في متأخر)؛ $only = مدير واحد (للتجربة)
    public static function sendAlert(array $plan, ?int $only = null): int
    {
        if (!$plan['alert']['count']) return 0;
        $ids = $only ? [$only] : array_column($plan['managers'], 'id');
        foreach ($ids as $id) {
            NotificationLog::send($id, 'طلبات متابعتها متأخرة', self::alertText($plan['alert']), 'تحذير', self::URL);
        }
        return count($ids);
    }
}
