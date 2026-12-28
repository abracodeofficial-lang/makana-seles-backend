<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use App\Models\{BoardTarget, City, InterestLevel, Lead, Neighborhood, PropertyType, Shift, LeaveType, AttendanceSetting, PermissionDuration};

class LookupController extends Controller
{
    // ── Cities ───────────────────────────────────────────────

    public function citiesIndex()
    {
        return response()->json([
            'status' => true,
            'data'   => City::orderBy('name')->get(),
        ]);
    }

    public function citiesStore(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'nullable|string|max:10|unique:cities,code',
        ], ['code.unique' => 'كود المدينة مستخدم (ممكن يكون لمدينة بالمحذوفات)']);
        return response()->json(['status' => true, 'data' => City::create($data)], 201);
    }

    public function citiesUpdate(Request $request, int $id)
    {
        $city = City::findOrFail($id);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'nullable|string|max:10|unique:cities,code,' . $id,
        ], ['code.unique' => 'كود المدينة مستخدم (ممكن يكون لمدينة بالمحذوفات)']);
        $city->update($data);
        return response()->json(['status' => true, 'data' => $city]);
    }

    public function citiesDestroy(int $id)
    {
        City::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── Neighborhoods ────────────────────────────────────────

    public function neighborhoodsIndex(int $cityId)
    {
        $list = Neighborhood::where('city_id', $cityId)
                    ->with('city:id,name')
                    ->orderBy('name')
                    ->get();
        return response()->json(['status' => true, 'data' => $list]);
    }

    public function neighborhoodsStore(Request $request)
    {
        $data = $request->validate([
            'name'    => 'required|string|max:100',
            'city_id' => 'required|exists:cities,id',
        ]);
        $nh = Neighborhood::create($data);
        return response()->json(['status' => true, 'data' => $nh->load('city:id,name')], 201);
    }

    public function neighborhoodsUpdate(Request $request, int $id)
    {
        $nh   = Neighborhood::findOrFail($id);
        $data = $request->validate([
            'name'    => 'required|string|max:100',
            'city_id' => 'required|exists:cities,id',
        ]);
        $nh->update($data);
        return response()->json(['status' => true, 'data' => $nh->load('city:id,name')]);
    }

    public function neighborhoodsDestroy(int $id)
    {
        Neighborhood::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── Property Types ───────────────────────────────────────

    public function propertyTypesIndex()
    {
        return response()->json([
            'status' => true,
            'data'   => PropertyType::orderBy('name')->get(),
        ]);
    }

    public function propertyTypesStore(Request $request)
    {
        $data = $request->validate([
            'name'      => 'required|string|max:100',
            'is_active' => 'boolean',
        ]);
        $data['is_active'] = $data['is_active'] ?? true;
        return response()->json(['status' => true, 'data' => PropertyType::create($data)], 201);
    }

    public function propertyTypesUpdate(Request $request, int $id)
    {
        $type = PropertyType::findOrFail($id);
        $data = $request->validate([
            'name'      => 'required|string|max:100',
            'is_active' => 'boolean',
        ]);
        $type->update($data);
        return response()->json(['status' => true, 'data' => $type]);
    }

    public function propertyTypesDestroy(int $id)
    {
        PropertyType::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── هدف بطاقات لوحتي ───────────────────────────────────

    public function boardTargetsIndex()
    {
        return response()->json(['status' => true, 'data' => BoardTarget::values()]);
    }

    public function boardTargetsUpdate(Request $request)
    {
        $data = $request->validate(
            collect(BoardTarget::KEYS)->mapWithKeys(fn($k) => [$k => 'sometimes|nullable|numeric|between:0.1,100'])->all(),
            ['*' => 'الهدف لازم يكون رقم من 0.1 إلى 100']
        );
        foreach ($data as $key => $percent) BoardTarget::updateOrCreate(['key' => $key], ['percent' => $percent]);
        return response()->json(['status' => true, 'data' => BoardTarget::values()]);
    }

    // ── درجات الاهتمام ───────────────────────────────────────

    public function interestLevelsIndex()
    {
        $levels = InterestLevel::sorted()->get(['id', 'key', 'name', 'color', 'is_active']);
        if (Gate::allows('settings.write')) {
            $counts = Lead::whereNotNull('update_status')->selectRaw('update_status, count(*) as c')->groupBy('update_status')->pluck('c', 'update_status');
            $levels->each(fn($l) => $l->setAttribute('leads_count', (int) ($counts[$l->name] ?? 0)));
        }
        return response()->json(['status' => true, 'data' => $levels]);
    }

    private function interestLevelData(Request $request, ?int $id = null): array
    {
        $request->merge(['name' => trim((string) $request->name)]);
        return $request->validate([
            'name'      => ['required', 'string', 'max:100', Rule::unique('interest_levels', 'name')->ignore($id)],
            'color'     => ['required', Rule::in(InterestLevel::COLORS)],
            'is_active' => 'boolean',
        ], ['name.required' => 'اسم الدرجة مطلوب', 'name.unique' => 'في درجة بنفس الاسم', 'color.required' => 'اختار لون', 'color.in' => 'اختار لون من القائمة']);
    }

    public function interestLevelsStore(Request $request)
    {
        $level = InterestLevel::create($this->interestLevelData($request) + ['sort_order' => (int) InterestLevel::max('sort_order') + 1]);
        return response()->json(['status' => true, 'data' => $level], 201);
    }

    // تغيير الاسم بيمشي على كل المهتمين اللي عليهم الدرجة (حتى المحذوفين)
    public function interestLevelsUpdate(Request $request, int $id)
    {
        $level = InterestLevel::findOrFail($id);
        $data  = $this->interestLevelData($request, $id);
        if (($data['is_active'] ?? true) === false && $this->lastActive($level)) return $this->levelError('لازم تضل درجة وحدة ظاهرة على الأقل');

        DB::transaction(function () use ($level, $data) {
            $old = $level->name;
            $level->update($data);
            if ($old !== $level->name) DB::table('leads')->where('update_status', $old)->update(['update_status' => $level->name]);
        });
        return response()->json(['status' => true, 'data' => $level]);
    }

    public function interestLevelsOrder(Request $request)
    {
        $ids = $request->validate(['ids' => 'required|array', 'ids.*' => 'integer|distinct|exists:interest_levels,id'])['ids'];
        DB::transaction(fn() => collect($ids)->each(fn($id, $i) => InterestLevel::whereKey($id)->update(['sort_order' => $i + 1])));
        return response()->json(['status' => true, 'message' => 'تم حفظ الترتيب']);
    }

    // درجة عليها مهتمين: لازم يتحدد وين ينتقلوا (move_to) قبل الحذف
    public function interestLevelsDestroy(Request $request, int $id)
    {
        $level = InterestLevel::findOrFail($id);
        if ($level->key === 'sold') return $this->levelError('هاي الدرجة مربوطة بحساب المبيعات، فبتقدر تغيّر اسمها بس ما بتنحذف');
        if ($this->lastActive($level)) return $this->levelError('لازم تضل درجة وحدة ظاهرة على الأقل');

        $request->validate(['move_to' => ['nullable', 'integer', Rule::notIn([$id]), 'exists:interest_levels,id']]);
        $to    = $request->move_to ? InterestLevel::find($request->move_to) : null;
        $leads = DB::table('leads')->where('update_status', $level->name);
        if (!$to && ($n = (clone $leads)->count())) return $this->levelError("في {$n} مهتم على هاي الدرجة، اختار لأي درجة ينتقلوا");

        DB::transaction(function () use ($leads, $level, $to) {
            if ($to) $leads->update(['update_status' => $to->name]);
            $level->delete();
        });
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    private function lastActive(InterestLevel $level): bool
    {
        return $level->is_active && !InterestLevel::where('is_active', true)->whereKeyNot($level->id)->exists();
    }

    private function levelError(string $message)
    {
        return response()->json(['status' => false, 'message' => $message], 422);
    }

    // ── تخصيص موظفي الأوبريشن لأنواع العقارات ──────────────────

    public function operationAssignmentsIndex()
    {
        return response()->json([
            'status' => true,
            'data'   => \App\Models\OperationPropertyTypeAssignment::with([
                'employee:id,full_name',
                'propertyType:id,name',
            ])->get(),
        ]);
    }

    public function operationAssignmentsStore(Request $request)
    {
        $data = $request->validate([
            'employee_id'      => 'required|exists:employees,id',
            'property_type_id' => 'required|exists:property_types,id',
        ]);
        // التخصيص المحذوف بيرجع بدل ما يتكرر (في فهرس فريد على الموظف + النوع)
        $assignment = \App\Models\OperationPropertyTypeAssignment::withTrashed()->firstOrCreate($data);
        if ($assignment->trashed()) $assignment->restore();
        return response()->json([
            'status' => true,
            'data'   => $assignment->load(['employee:id,full_name', 'propertyType:id,name']),
        ], 201);
    }

    public function operationAssignmentsDestroy(int $id)
    {
        \App\Models\OperationPropertyTypeAssignment::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── تخصيص الأخصائيين لأنواع العقارات ──────────────────

    public function specialistAssignmentsIndex()
    {
        return response()->json([
            'status' => true,
            'data'   => \App\Models\SpecialistPropertyTypeAssignment::with(['employee:id,full_name', 'propertyType:id,name'])->get(),
        ]);
    }

    public function specialistAssignmentsStore(Request $request)
    {
        $data = $request->validate([
            'employee_id'      => 'required|exists:employees,id',
            'property_type_id' => 'required|exists:property_types,id',
        ], [
            'employee_id.required'      => 'اختر الأخصائي',
            'property_type_id.required' => 'اختر نوع العقار',
        ]);
        $assignment = \App\Models\SpecialistPropertyTypeAssignment::withTrashed()->firstOrCreate($data);
        if ($assignment->trashed()) $assignment->restore();
        return response()->json([
            'status' => true,
            'data'   => $assignment->load(['employee:id,full_name', 'propertyType:id,name']),
        ], 201);
    }

    public function specialistAssignmentsDestroy(int $id)
    {
        \App\Models\SpecialistPropertyTypeAssignment::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── Shifts ───────────────────────────────────────────────

    public function shiftsIndex()
    {
        return response()->json([
            'status' => true,
            'data'   => Shift::orderBy('name')->get(),
        ]);
    }

    public function shiftsStore(Request $request)
    {
        $data = $request->validate([
            'name'                   => 'required|string|max:100',
            'start_time'             => 'required|date_format:H:i',
            'end_time'               => 'required|date_format:H:i',
            'late_tolerance_minutes' => 'required|integer|min:0',
        ]);
        return response()->json(['status' => true, 'data' => Shift::create($data)], 201);
    }

    public function shiftsUpdate(Request $request, int $id)
    {
        $shift = Shift::findOrFail($id);
        $data  = $request->validate([
            'name'                   => 'required|string|max:100',
            'start_time'             => 'required|date_format:H:i',
            'end_time'               => 'required|date_format:H:i',
            'late_tolerance_minutes' => 'required|integer|min:0',
        ]);
        $shift->update($data);
        return response()->json(['status' => true, 'data' => $shift]);
    }

    public function shiftsDestroy(int $id)
    {
        Shift::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── Leave Types ──────────────────────────────────────────

    public function leaveTypesIndex()
    {
        return response()->json([
            'status' => true,
            'data'   => LeaveType::orderBy('name')->get(),
        ]);
    }

    public function leaveTypesStore(Request $request)
    {
        $data = $request->validate([
            'name'                => 'required|string|max:100',
            'total_days'          => 'required|integer|min:1',
            'prorate'             => 'boolean',
            'deduct_from_type_id' => 'nullable|exists:leave_types,id',
            'requires_attachment' => 'boolean',
            'is_active'           => 'boolean',
        ]);
        $data['is_active'] = $data['is_active'] ?? true;
        if (!empty($data['deduct_from_type_id']) && LeaveType::whereKey($data['deduct_from_type_id'])->whereNotNull('deduct_from_type_id')->exists()) {
            return response()->json(['status' => false, 'message' => 'النوع المختار هو نفسه بينخصم من نوع تاني — اختار نوع إله رصيد مستقل'], 422);
        }
        return response()->json(['status' => true, 'data' => LeaveType::create($data)], 201);
    }

    public function leaveTypesUpdate(Request $request, int $id)
    {
        $type = LeaveType::findOrFail($id);
        $data = $request->validate([
            'name'                => 'required|string|max:100',
            'total_days'          => 'required|integer|min:1',
            'prorate'             => 'boolean',
            'deduct_from_type_id' => 'nullable|exists:leave_types,id|not_in:' . $id,
            'requires_attachment' => 'boolean',
            'is_active'           => 'boolean',
        ]);
        // ما بينفع ينخصم من نوع هو نفسه بينخصم من نوع تالت (سلسلة)
        if (!empty($data['deduct_from_type_id']) && LeaveType::whereKey($data['deduct_from_type_id'])->whereNotNull('deduct_from_type_id')->exists()) {
            return response()->json(['status' => false, 'message' => 'النوع المختار هو نفسه بينخصم من نوع تاني — اختار نوع إله رصيد مستقل'], 422);
        }
        if (!empty($data['deduct_from_type_id']) && LeaveType::where('deduct_from_type_id', $id)->exists()) {
            return response()->json(['status' => false, 'message' => 'في أنواع بتنخصم من هالنوع — ما بينفع يصير هو كمان منخصم من نوع تاني'], 422);
        }
        $type->update($data);
        return response()->json(['status' => true, 'data' => $type]);
    }

    public function leaveTypesDestroy(int $id)
    {
        LeaveType::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── Permission Durations ─────────────────────────────────

    public function permissionDurationsIndex()
    {
        return response()->json([
            'status' => true,
            'data'   => PermissionDuration::orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    public function permissionDurationsStore(Request $request)
    {
        $data = $request->validate([
            'name'       => 'required|string|max:100',
            'sort_order' => 'integer|min:0',
        ]);
        return response()->json(['status' => true, 'data' => PermissionDuration::create($data)], 201);
    }

    public function permissionDurationsUpdate(Request $request, int $id)
    {
        $dur  = PermissionDuration::findOrFail($id);
        $data = $request->validate([
            'name'       => 'required|string|max:100',
            'sort_order' => 'integer|min:0',
        ]);
        $dur->update($data);
        return response()->json(['status' => true, 'data' => $dur]);
    }

    public function permissionDurationsDestroy(int $id)
    {
        PermissionDuration::findOrFail($id)->delete();
        return response()->json(['status' => true, 'message' => 'تم الحذف']);
    }

    // ── Attendance Settings ───────────────────────────────────

    public function attendanceSettingsShow()
    {
        return response()->json([
            'status' => true,
            'data'   => AttendanceSetting::current(),
        ]);
    }

    public function attendanceSettingsUpdate(Request $request)
    {
        $data = $request->validate([
            'late_tolerance_minutes'    => 'required|integer|min:0',
            'overtime_multiplier'       => 'required|numeric|min:1',
            'deduction_after_late_days' => 'required|integer|min:0',
        ]);
        $setting = AttendanceSetting::current();
        $setting->update($data);
        return response()->json(['status' => true, 'data' => $setting]);
    }
}
