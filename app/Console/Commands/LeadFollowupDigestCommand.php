<?php

namespace App\Console\Commands;

use App\Models\{AttendanceSetting, LeadFollowupSetting};
use App\Services\LeadFollowupDigest;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

// أتمتة المتابعة — بتشتغل كل دقيقة وبتبعت مرة باليوم بعد وقت الإرسال (أيام العمل بس):
//   • لكل موظف: عدد متابعاته المستحقة اليوم والمتأخرة
//   • للمدراء: الطلبات المتأخرة أكتر من X يوم، موزعة حسب الموظف
class LeadFollowupDigestCommand extends Command
{
    protected $signature   = 'leads:followup-digest {--dry : اعرض شو رح ينبعت بدون إرسال}';
    protected $description = 'Daily follow-up digest for employees and overdue alert for managers';

    // إذا انفعّلت الأتمتة بعد وقت الإرسال بكتير، ما منبعت لنفس اليوم
    private const WINDOW_HOURS = 3;

    public function handle(): int
    {
        $s   = LeadFollowupSetting::current();
        $tz  = config('app.business_timezone', 'Asia/Riyadh');
        $now = Carbon::now($tz);
        $today = $now->toDateString();

        if ($this->option('dry')) {
            $this->line(json_encode(LeadFollowupDigest::plan($s->overdue_days), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return self::SUCCESS;
        }

        if (!$s->digest_enabled && !$s->alert_enabled) return self::SUCCESS;
        if (in_array($now->dayOfWeek, AttendanceSetting::current()->weekendDays(), true)) return self::SUCCESS;

        $at = Carbon::parse("$today {$s->send_time}", $tz);
        if ($now->lt($at) || $now->gt($at->copy()->addHours(self::WINDOW_HOURS))) return self::SUCCESS;

        $needDigest = $s->digest_enabled && $s->last_digest_on?->toDateString() !== $today;
        $needAlert  = $s->alert_enabled && $s->last_alert_on?->toDateString() !== $today;
        if (!$needDigest && !$needAlert) return self::SUCCESS;

        // منسجّل قبل الإرسال حتى لو صار خطأ بالنص ما يتكرر الإرسال كل دقيقة
        $s->forceFill(array_filter([
            'last_digest_on' => $needDigest ? $today : null,
            'last_alert_on'  => $needAlert ? $today : null,
        ]))->save();

        $plan = LeadFollowupDigest::plan($s->overdue_days);
        if ($needDigest) $this->info('digests: ' . LeadFollowupDigest::sendDigests($plan));
        if ($needAlert)  $this->info('alerts: ' . LeadFollowupDigest::sendAlert($plan));

        return self::SUCCESS;
    }
}
