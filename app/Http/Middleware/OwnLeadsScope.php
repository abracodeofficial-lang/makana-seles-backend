<?php

namespace App\Http\Middleware;

use App\Models\{Lead, LeadRequest, LeadRequestUpdate, Visit};
use Closure;
use Illuminate\Http\Request;

// كل موظف على مهتمينه بس (الأدمن واللي عنده اعتماد المهتمين بيشوفوا الكل، والأخصائي إله SpecialistScope).
// القوائم والأرقام والتصدير بتتقيد بـ Lead::visibleTo، وهون بنحمي أي مهتم أو طلب أو زيارة بالرقم
class OwnLeadsScope
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $path = preg_replace('#^api/#', '', $request->path());
        if (!$user || !preg_match('#^(leads|lead-requests|lead-request-updates|visits)(/|$)#', $path) || !$user->ownLeadsOnly()) return $next($request);

        abort_if($path === 'leads/operation-dashboard', 403, 'هاي الصفحة للمدير بس');

        $leadId = match (true) {
            preg_match('#^leads/(\d+)(/|$)#', $path, $m) === 1          => (int) $m[1],
            preg_match('#^lead-requests/(\d+)(/|$)#', $path, $m) === 1  => LeadRequest::whereKey($m[1])->value('lead_id'),
            preg_match('#^lead-request-updates/(\d+)$#', $path, $m) === 1 => LeadRequest::whereKey(LeadRequestUpdate::whereKey($m[1])->value('lead_request_id'))->value('lead_id'),
            preg_match('#^visits/(\d+)(/|$)#', $path, $m) === 1         => Visit::whereKey($m[1])->value('lead_id'),
            $path === 'visits' && $request->isMethod('POST')            => $request->input('lead_id'),
            default => null,
        };
        // مهتم مش موجود: الكنترولر بيرد 404 أو خطأ الحقل
        if (is_numeric($leadId) && Lead::whereKey($leadId)->exists()) {
            abort_unless(Lead::whereKey($leadId)->visibleTo($user)->exists(), 403, 'هاد المهتم عند موظف تاني');
        }
        return $next($request);
    }
}
