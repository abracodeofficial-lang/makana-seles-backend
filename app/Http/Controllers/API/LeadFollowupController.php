<?php

namespace App\Http\Controllers\API;

use App\Models\LeadFollowupSetting;
use App\Services\LeadFollowupDigest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// إعدادات أتمتة المتابعة + معاينة شو رح ينبعت + تجربة على المستخدم نفسه
class LeadFollowupController extends BaseController
{
    private function guard(Request $request): void
    {
        $u = $request->user();
        abort_unless($u->isAdmin() || $u->hasPermission('leads', 'approve'), 403, 'ما عندك صلاحية');
    }

    // GET /api/lead-followup — الإعدادات + المعاينة
    public function show(Request $request): JsonResponse
    {
        $this->guard($request);
        $s = LeadFollowupSetting::current();
        $plan = LeadFollowupDigest::plan($s->overdue_days);
        $plan['employees'] = array_map(fn($e) => $e + ['text' => LeadFollowupDigest::digestText($e)], $plan['employees']);
        $plan['alert']['text'] = $plan['alert']['count'] ? LeadFollowupDigest::alertText($plan['alert']) : null;

        return $this->success(['settings' => $s, 'preview' => $plan]);
    }

    // PUT /api/lead-followup
    public function update(Request $request): JsonResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'digest_enabled' => 'sometimes|boolean',
            'alert_enabled'  => 'sometimes|boolean',
            'send_time'      => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'overdue_days'   => 'sometimes|integer|min:1|max:60',
        ]);
        $s = LeadFollowupSetting::current();
        $s->update($data);
        return $this->success($s->fresh(), 'تم حفظ إعدادات الأتمتة');
    }

    // POST /api/lead-followup/test — بيبعت الملخص وتنبيه المدير للمستخدم نفسه بس
    public function test(Request $request): JsonResponse
    {
        $this->guard($request);
        $me   = $request->user()->id;
        $plan = LeadFollowupDigest::plan(LeadFollowupSetting::current()->overdue_days);

        $digest = LeadFollowupDigest::sendDigests($plan, $me);
        $alert  = LeadFollowupDigest::sendAlert($plan, $me);

        if (!$digest && !$alert) {
            return $this->success(null, 'ما في شي ينبعتلك اليوم (ما عندك متابعات، وما في طلبات متأخرة)');
        }
        return $this->success(null, 'انبعتلك ' . ($digest ? 'ملخص متابعاتك' : '') . ($digest && $alert ? ' و' : '') . ($alert ? 'تنبيه المتأخر' : '') . ' — شوف الإشعارات');
    }
}
