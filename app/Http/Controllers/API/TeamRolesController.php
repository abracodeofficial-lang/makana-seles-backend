<?php

namespace App\Http\Controllers\API;

use App\Models\{Employee, LeadRequest, OperationPropertyTypeAssignment, SpecialistPropertyTypeAssignment};
use App\Support\PermissionPages;
use Illuminate\Http\JsonResponse;

// GET /api/team-roles — مين بأي دور (لدليل الاستخدام). لأي موظف مسجّل دخول
// بدون جوالات ولا إيميلات ولا رواتب. مفاتيح الأدوار نفس أقسام الدليل بالواجهة
class TeamRolesController extends BaseController
{
    private const ACTIONS = ['view', 'add', 'edit', 'delete', 'export', 'approve'];

    public function index(): JsonResponse
    {
        $open = fn() => LeadRequest::whereHas('lead')->where('request_status', '!=', 'مغلق');
        $operation  = OperationPropertyTypeAssignment::pluck('employee_id')
            ->merge($open()->distinct()->pluck('operation_employee_id'))->filter()->flip();
        $specialist = SpecialistPropertyTypeAssignment::pluck('employee_id')
            ->merge($open()->distinct()->pluck('broker_employee_id'))->filter()->flip();
        $pages = array_keys(PermissionPages::all());

        $rows = Employee::active()->with(['department:id,name', 'permissionGroups.pages', 'permissionOverrides'])
            ->orderBy('full_name')->get()
            ->map(function (Employee $e) use ($operation, $specialist, $pages) {
                // نفس منطق Employee::hasPermission بس من البيانات المحمّلة (بدون استعلام لكل صلاحية)
                $can = function (string $page, string $action) use ($e): bool {
                    $col = "can_{$action}";
                    $override = $e->permissionOverrides->firstWhere('page_key', $page);
                    if ($override && $override->{$col} !== null) return (bool) $override->{$col};
                    return $e->permissionGroups->contains(
                        fn($g) => $g->pages->contains(fn($p) => $p->page_key === $page && $p->{$col})
                    );
                };
                $admin = $e->permissionGroups->contains('name', 'مدير النظام')
                    || collect($pages)->every(fn($p) => collect(self::ACTIONS)->every(fn($a) => $can($p, $a)));

                $roles = [];
                if ($admin || $can('leads', 'approve')) $roles[] = 'manager';
                if ($operation->has($e->id)) $roles[] = 'operation';
                if ($e->is_specialist || $specialist->has($e->id)) $roles[] = 'specialist';
                // المدير عنده كل الصلاحيات، فما منعدّها أدوار إضافية إله
                if (!$admin) {
                    if ($can('properties', 'add')) $roles[] = 'data-entry';
                    if ($can('publishing', 'edit') || $can('marketing', 'view')) $roles[] = 'publishing';
                    if ($can('employees', 'edit')) $roles[] = 'hr';
                }

                return [
                    'id'         => $e->id,
                    'full_name'  => $e->full_name,
                    'job_title'  => $e->job_title,
                    'department' => $e->department?->name,
                    'roles'      => $roles,
                    'has_access' => (bool) $e->email && $e->permissionGroups->isNotEmpty(),
                ];
            });

        return $this->success($rows);
    }
}
