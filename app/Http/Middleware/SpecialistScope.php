<?php

namespace App\Http\Middleware;

use App\Models\{Employee, LeadRequest, LeadRequestUpdate};
use Closure;
use Illuminate\Http\{JsonResponse, Request};

// الأخصائي (مش أدمن): بيشتغل على طلباته بس — تحديث، مرحلة، حالة الطلب، حالة العقار، حالة الزيارة.
// ما بيعدّل بيانات المهتم ولا الأوبريشن، وما بيوصله أي شي عن الأوبريشن
class SpecialistScope
{
    private const HIDDEN = ['operation_employee', 'operation_employee_id', 'operation_status', 'handover_employee', 'handed_over_by',
        'created_by', 'update_notes', 'by_operation'];

    // أي عقار جوا طلب أو زيارة بيوصله بهالحقول بس — بدون المالك والعمولة والصك وباقي الأقسام
    private const PROPERTY_KEYS = ['id', 'property_code', 'trial_property_code', 'name', 'property_type_id', 'city_id', 'neighborhood_id',
        'listed_price', 'status', 'property_type', 'city', 'neighborhood'];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (!$user || !$user->isLimitedSpecialist()) return $next($request);

        $path = preg_replace('#^api/#', '', $request->path());
        $covered = (bool) preg_match('#^(leads|lead-requests|lead-request-updates|visits|team-dashboard|team-roles|properties|property-drafts|owners|publishing)(/|$)|(^|/)operation-assignments(/|$)#', $path);
        if (!$covered) return $next($request);

        abort_unless($this->allowed($request->method(), $path, $user), 403, 'صلاحيتك للتحديث وحالة الطلب على عملائك بس');

        $response = $next($request);
        if ($response instanceof JsonResponse && $response->getStatusCode() < 400) {
            $data = $response->getData(true);
            if ($path === 'team-roles') {
                $data['data'] = array_values(array_filter($data['data'] ?? [], fn($e) => $e['id'] === $user->id || !in_array('operation', $e['roles'], true)));
            }
            $response->setData($this->scrub($data, $user, $user->visibleNoteAuthors()));
        }
        return $response;
    }

    private function allowed(string $method, string $path, Employee $user): bool
    {
        $mine = fn() => LeadRequest::where('broker_employee_id', $user->id);
        if ($method === 'HEAD') $method = 'GET';

        return match (true) {
            $method === 'GET' && in_array($path, ['lead-requests/board', 'lead-requests/clients', 'lead-requests/visits', 'team-roles'], true) => true,
            $method === 'GET' && $path === "team-dashboard/employee/{$user->id}" => true,
            $method === 'GET' && preg_match('#^leads/(\d+)$#', $path, $m) === 1 => $mine()->where('lead_id', $m[1])->exists(),
            $method === 'GET' && preg_match('#^lead-requests/(\d+)/property$#', $path, $m) === 1 => $mine()->whereKey($m[1])->exists(),
            $method === 'POST' && preg_match('#^lead-requests/(\d+)/updates$#', $path, $m) === 1 => $mine()->whereKey($m[1])->exists(),
            $method === 'PATCH' && preg_match('#^lead-requests/(\d+)/(stage|status|property-status)$#', $path, $m) === 1 => $mine()->whereKey($m[1])->exists(),
            $method === 'PATCH' && preg_match('#^lead-requests/visits/\d+$#', $path) === 1 => true, // الكنترولر بيتأكد إنها زيارته
            $method === 'PUT' && preg_match('#^lead-request-updates/(\d+)$#', $path, $m) === 1 =>
                LeadRequestUpdate::whereKey($m[1])->where('employee_id', $user->id)->whereIn('lead_request_id', $mine()->select('id'))->exists(),
            default => false,
        };
    }

    private function scrub(array $v, Employee $user, array $authors): array
    {
        // ملف المهتم: طلباته هو بس
        if (isset($v['requests']) && is_array($v['requests'])) {
            $v['requests'] = array_values(array_filter($v['requests'],
                fn($r) => !is_array($r) || !array_key_exists('broker_employee_id', $r) || (int) $r['broker_employee_id'] === (int) $user->id));
        }
        // سجل الطلب: بدون سطور الأوبريشن
        if (isset($v['updates']) && is_array($v['updates'])) {
            $op = (int) ($v['operation_employee_id'] ?? 0);
            $v['updates'] = array_values(array_filter($v['updates'], fn($u) => !is_array($u) || self::visible($u, $user, $authors, $op)));
        }
        if (isset($v['last_note']['mine']) && !$v['last_note']['mine']) $v['last_note'] = null;
        if (isset($v['editor']['id']) && !in_array((int) $v['editor']['id'], $authors, true)) $v['editor'] = null;
        if (isset($v['assigned_employee']['id']) && (int) $v['assigned_employee']['id'] !== (int) $user->id) $v['assigned_employee'] = null;
        if (isset($v['operation']) && is_string($v['operation'])) $v['operation'] = null;

        $only = fn($p) => is_array($p) ? array_intersect_key($p, array_flip(self::PROPERTY_KEYS)) : $p;
        if (isset($v['property'])) $v['property'] = $only($v['property']);
        if (isset($v['properties']) && is_array($v['properties'])) $v['properties'] = array_map($only, $v['properties']);

        foreach ($v as $k => $x) {
            if (is_string($k) && in_array($k, self::HIDDEN, true)) unset($v[$k]);
            elseif (is_array($x)) $v[$k] = $this->scrub($x, $user, $authors);
        }
        return $v;
    }

    private static function visible(array $u, Employee $user, array $authors, int $op): bool
    {
        $by = (int) ($u['employee_id'] ?? 0);
        if ($by === (int) $user->id) return true;
        if ($by === $op || !in_array($by, $authors, true)) return false;
        return !(($u['type'] ?? '') === 'system' && str_contains((string) ($u['body'] ?? ''), 'أوبريشن'));
    }
}
