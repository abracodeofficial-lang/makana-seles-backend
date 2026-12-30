<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Http\Controllers\API\{
    AuthController,
    OwnerController,
    PropertyController,
    LeadController,
    VisitController,
    EmployeeController,
    AttendanceController,
    PunchController,
    LeaveRequestController,
    PermissionRequestController,
    PermissionGroupController,
    EmployeePermissionController,
    NotificationController,
    LookupController,
};
use App\Models\{City, Neighborhood, Department, ContractType, Shift};

// ============================================================
// AUTH — بدون توثيق
// ============================================================
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('reset-password',  [AuthController::class, 'resetPassword']);
});

// برنامج ربط الواتساب على كمبيوتر المكتب — بمفتاح الجهاز (X-Gateway-Token) مو بتوكن مستخدم
// مسارات عامة لموديول النشر (Feed بيوت بتوكن، وصور الإعلانات).
// تحت /api لأن .htaccess السيرفر بيوجّه /api بس لـ Laravel. الصور بدون حد طلبات: بيوت وووردبريس بينزلوها دفعة وحدة.
Route::get('feeds/bayut.xml', [\App\Http\Controllers\FeedController::class, 'bayut']);
Route::get('media/property-images/{uuid}', [\App\Http\Controllers\FeedController::class, 'image'])
    ->whereUuid('uuid')->withoutMiddleware('throttle:api');

Route::prefix('wa-gateway')->middleware('throttle:120,1')->controller(\App\Http\Controllers\API\WaGatewayController::class)->group(function () {
    Route::post('heartbeat', 'heartbeat');
    Route::get('next',       'next');
    Route::post('report',    'report');
});

// المفتاح العام لإشعارات الجهاز (Web Push) — عام بطبيعته
Route::get('push/public-key', [\App\Http\Controllers\API\PushController::class, 'publicKey']);

// ============================================================
// LOOKUP — بيانات القوائم (بدون توثيق)
// ============================================================
Route::prefix('lookup')->group(function () {
    Route::get('directions', fn() => response()->json(\App\Support\Directions::SHOWN));
    Route::get('price-categories', fn() => response()->json(collect(\App\Support\PriceCategories::LABELS)->map(fn($label, $value) => compact('value', 'label'))->values()));
    Route::get('cities', function () {
        return response()->json(City::orderBy('name')->get(['id', 'name']));
    });
    Route::get('neighborhoods', function (Request $request) {
        // كل الأحياء مع مناطقها (صندوق إضافة العقار عند المهتم)
        if ($request->boolean('all')) return response()->json(Neighborhood::with('city:id,name')->orderBy('name')->get(['id', 'name', 'city_id']));
        return response()->json(
            Neighborhood::where('city_id', $request->city_id)->orderBy('name')->get(['id', 'name'])
        );
    });
    Route::get('hr', function () {
        return response()->json([
            'departments'    => Department::where('is_active', true)->get(['id', 'name']),
            'contract_types' => ContractType::get(['id', 'name']),
            'shifts'         => Shift::get(['id', 'name']),
        ]);
    });
});

// ============================================================
// كل الروتات التالية تحتاج Sanctum Token
// ============================================================
Route::middleware(['auth:sanctum', \App\Http\Middleware\SpecialistScope::class, \App\Http\Middleware\OwnLeadsScope::class])->group(function () {

    // Auth
    Route::prefix('auth')->group(function () {
        Route::get('me',              [AuthController::class, 'me']);
        Route::post('logout',         [AuthController::class, 'logout']);
        Route::post('change-password',[AuthController::class, 'changePassword']);
    });

    // ── SALES MODULE ────────────────────────────────────────

    // الملاك
    Route::prefix('owners')->group(function () {
        Route::get('/',                [OwnerController::class, 'index'])->middleware('can:owners.view');
        Route::post('/',               [OwnerController::class, 'store'])->middleware('can:owners.add');
        Route::get('export',           [OwnerController::class, 'export'])->middleware('can:owners.view');
        Route::get('phone-check',      [OwnerController::class, 'phoneCheck'])->middleware('can:owners.add');
        Route::get('{id}',             [OwnerController::class, 'show'])->middleware('can:owners.view');
        Route::put('{id}',             [OwnerController::class, 'update'])->middleware('can:owners.edit');
        Route::delete('{id}',          [OwnerController::class, 'destroy'])->middleware('can:owners.delete');
        Route::get('{id}/properties',  [OwnerController::class, 'properties'])->middleware('can:owners.view');
    });

    // لوحتي (الملاك) — لموظف الأوبريشن
    Route::get('owner-board/team', [\App\Http\Controllers\API\OwnerBoardController::class, 'team']);
    Route::prefix('owner-board')->middleware('can:owners_board.view')->controller(\App\Http\Controllers\API\OwnerBoardController::class)->group(function () {
        Route::get('/',              'index');
        Route::post('assign',        'assign')->middleware('can:owners.edit');
        Route::post('team',          'addMember');
        Route::delete('team/{id}',   'removeMember')->whereNumber('id');
        Route::get('{id}',           'show')->whereNumber('id');
        Route::post('{id}/updates',  'addUpdate')->whereNumber('id');
        Route::patch('{id}/journey', 'journey')->whereNumber('id');
    });

    // موديول النشر (الفحص بالـ Gates بالكنترولر)
    Route::prefix('publishing')->controller(\App\Http\Controllers\API\PublishingController::class)->group(function () {
        Route::get('/',                                 'index');
        Route::get('settings',                          'settings');
        Route::put('settings',                          'updateSettings');
        Route::post('settings/regenerate-feed-token',   'regenerateFeedToken');
        Route::post('settings/test-wordpress',          'testWordpress');
        Route::get('properties/{id}',                   'show');
        Route::post('properties/{id}/approve',          'approve');
        Route::post('properties/{id}/publish',          'publish');
        Route::post('properties/{id}/unpublish',        'unpublish');
        Route::post('properties/{id}/return',           'returnToEntry');
        Route::post('properties/{id}/confirm/{platform}', 'confirmManual');
        Route::get('properties/{id}/pack',              'pack');
        Route::get('properties/{id}/images-zip',        'imagesZip');
    });

    // مسودات العقارات
    Route::prefix('property-drafts')->middleware('can:property.write')->controller(\App\Http\Controllers\API\PropertyDraftController::class)->group(function () {
        Route::get('/',        'index');
        Route::post('/',       'store');
        Route::put('{id}',     'update');
        Route::delete('{id}',  'destroy');
    });

    // العقارات
    Route::prefix('properties')->group(function () {
        Route::get('/',                             [PropertyController::class, 'index'])->middleware('can:property.view');
        Route::post('{id}/ready',                   [PropertyController::class, 'markReady']);
        Route::post('{id}/images',                  [PropertyController::class, 'uploadImages']);
        Route::delete('{id}/images/{imageId}',      [PropertyController::class, 'deleteImage']);
        Route::post('/',                            [PropertyController::class, 'store']);
        Route::get('next-code',                     [PropertyController::class, 'nextCode'])->middleware('can:property.write');
        Route::get('export',                        [PropertyController::class, 'export'])->middleware('can:property.view');
        // المالية: الحجز واستمارته
        Route::get('booking-customers',             [\App\Http\Controllers\API\PropertyBookingController::class, 'customers'])->middleware('can:booking.write');
        Route::get('booking-stamp',                 [\App\Http\Controllers\API\PropertyBookingController::class, 'stamp'])->middleware('can:booking.view');
        Route::post('booking-stamp',                [\App\Http\Controllers\API\PropertyBookingController::class, 'saveStamp']);
        Route::get('{id}/booking',                  [\App\Http\Controllers\API\PropertyBookingController::class, 'show'])->middleware('can:booking.view');
        Route::post('{id}/booking',                 [\App\Http\Controllers\API\PropertyBookingController::class, 'save'])->middleware('can:booking.write');
        Route::delete('{id}/booking',               [\App\Http\Controllers\API\PropertyBookingController::class, 'destroy'])->middleware('can:booking.write');
        Route::get('{id}/booking/id-image',         [\App\Http\Controllers\API\PropertyBookingController::class, 'idImage'])->middleware('can:booking.view');
        Route::get('{id}',                          [PropertyController::class, 'show'])->middleware('can:property.view');
        Route::put('{id}',                          [PropertyController::class, 'update']);
        Route::patch('{id}/status',                 [PropertyController::class, 'changeStatus'])->middleware('can:property.status');
        Route::delete('{id}',                       [PropertyController::class, 'destroy']);
        Route::post('{id}/documents',               [PropertyController::class, 'uploadDocument']);
        Route::get('{id}/documents/{docId}/file',   [PropertyController::class, 'documentFile'])->middleware('can:property.view');
        Route::delete('{id}/documents/{docId}',     [PropertyController::class, 'deleteDocument']);
    });

    // المحذوفات (للأدمن فقط — الفحص بالكنترولر)
    Route::prefix('trash')->controller(\App\Http\Controllers\API\TrashController::class)->group(function () {
        Route::get('summary',            'summary');
        Route::get('/',                  'index');
        Route::post('{type}/{id}/restore', 'restore');
    });

    // سجل العمليات (للأدمن فقط — الفحص بالكنترولر)
    Route::get('audit-logs', [\App\Http\Controllers\API\AuditLogController::class, 'index']);

    // المهتمون
    Route::prefix('leads')->group(function () {
        Route::get('/',                        [LeadController::class, 'index']);
        Route::post('/',                       [LeadController::class, 'store']);
        Route::get('operation-dashboard',      [LeadController::class, 'operationDashboard']);
        Route::get('export',                   [LeadController::class, 'export']);
        Route::get('phone-check',              [LeadController::class, 'phoneCheck']);
        Route::get('property-lookup',          [LeadController::class, 'propertyLookup']);
        Route::get('property-suggest',         [LeadController::class, 'propertySuggest']);
        Route::post('property',                [LeadController::class, 'propertyStore']);
        Route::get('{id}',                     [LeadController::class, 'show']);
        Route::put('{id}',                     [LeadController::class, 'update']);
        Route::delete('{id}',                  [LeadController::class, 'destroy']);
        Route::patch('{id}/status',            [LeadController::class, 'updateStatus']);
        Route::patch('{id}/operation-status',  [LeadController::class, 'updateOperationStatus']);
        Route::patch('{id}/assign-specialist', [LeadController::class, 'assignSpecialist']);
        Route::patch('{id}/specialist-stage',  [LeadController::class, 'updateSpecialistStage']);
        Route::post('{id}/requests',           [\App\Http\Controllers\API\LeadRequestController::class, 'store']);
    });

    // طلبات المهتم (مهتم × عقار) وسجل تحديثاتها
    Route::prefix('lead-requests')->controller(\App\Http\Controllers\API\LeadRequestController::class)->group(function () {
        Route::get('board',                     'board')->middleware('can:my_board.view');
        Route::get('clients',                   'clients')->middleware('can:my_board.view');
        Route::get('visits',                    'visits')->middleware('can:my_board.view');
        Route::patch('visits/{id}',             'visitStatus')->middleware('can:my_board.view');
        Route::get('transfer-options',          'transferOptions');
        Route::post('bulk-transfer',            'bulkTransfer');
        Route::post('{id}/updates',             'addUpdate');
        Route::post('{id}/location',            'location')->whereNumber('id');
        Route::patch('{id}/handover',           'handover');
        Route::patch('{id}/stage',              'stage');
        Route::patch('{id}/operation-status',   'operationStatus');
        Route::patch('{id}/operation-employee', 'operationEmployee');
        Route::patch('{id}/status',             'status');
        Route::get('{id}/property',             'propertyDetails')->whereNumber('id');
        Route::delete('{id}',                   'destroy');
    });
    Route::put('lead-request-updates/{id}', [\App\Http\Controllers\API\LeadRequestController::class, 'editUpdate']);
    Route::get('team-roles', [\App\Http\Controllers\API\TeamRolesController::class, 'index']);
    Route::get('team-dashboard', [\App\Http\Controllers\API\TeamDashboardController::class, 'index']);
    Route::get('team-dashboard/employee/{id}', [\App\Http\Controllers\API\TeamDashboardController::class, 'employee'])->whereNumber('id');

    // أتمتة المتابعة (ملخص صباحي + تنبيه المدير بالمتأخر)
    Route::get('lead-followup',       [\App\Http\Controllers\API\LeadFollowupController::class, 'show']);
    Route::put('lead-followup',       [\App\Http\Controllers\API\LeadFollowupController::class, 'update']);
    Route::post('lead-followup/test', [\App\Http\Controllers\API\LeadFollowupController::class, 'test']);

    // الزيارات
    Route::prefix('visits')->group(function () {
        Route::get('/',              [VisitController::class, 'index']);
        Route::post('/',             [VisitController::class, 'store']);
        Route::patch('{id}/confirm', [VisitController::class, 'confirm']);
        Route::patch('{id}/cancel',  [VisitController::class, 'cancel']);
    });

    // ── HR MODULE ────────────────────────────────────────────

    // الموظفون
    Route::prefix('employees')->group(function () {
        Route::get('/',                         [EmployeeController::class, 'index']);
        Route::post('/',                        [EmployeeController::class, 'store']);
        Route::post('quick-specialist',         [EmployeeController::class, 'storeQuickSpecialist']);
        Route::post('send-welcome-emails',      [EmployeeController::class, 'sendWelcomeEmails']);
        Route::get('{id}',                      [EmployeeController::class, 'show']);
        Route::put('{id}',                      [EmployeeController::class, 'update']);
        Route::patch('{id}/reset-password',     [EmployeeController::class, 'resetPassword']);
        Route::patch('{id}/suspend',            [EmployeeController::class, 'suspend']);
        Route::patch('{id}/activate',           [EmployeeController::class, 'activate']);
        Route::post('{id}/salary',              [EmployeeController::class, 'updateSalary']);
        Route::post('{id}/documents',           [EmployeeController::class, 'uploadDocument']);
        Route::delete('{id}/documents/{docId}', [EmployeeController::class, 'deleteDocument']);
        Route::get('{id}/leave-balances',       [EmployeeController::class, 'leaveBalances']);
        Route::patch('{id}/hire-date',          [EmployeeController::class, 'updateHireDate']);
        Route::patch('{id}/permission-group',   [EmployeePermissionController::class, 'updateGroup']);
        Route::get('{id}/permissions',          [EmployeePermissionController::class, 'show']);
        Route::put('{id}/permissions',          [EmployeePermissionController::class, 'update']);
    });

    // مجموعات الصلاحيات (الأدوار)
    Route::prefix('permission-groups')->group(function () {
        Route::get('/',       [PermissionGroupController::class, 'index']);
        Route::post('/',      [PermissionGroupController::class, 'store']);
        Route::get('{id}',    [PermissionGroupController::class, 'show']);
        Route::put('{id}',    [PermissionGroupController::class, 'update']);
        Route::delete('{id}', [PermissionGroupController::class, 'destroy']);
    });

    // الحضور والانصراف (إدارة)
    Route::prefix('attendance')->group(function () {
        Route::get('/',             [AttendanceController::class, 'index']);
        Route::post('/',            [AttendanceController::class, 'store']);
        Route::get('export',        [AttendanceController::class, 'export']);
        Route::get('online',        [AttendanceController::class, 'online']);
        Route::patch('{id}/approve',[AttendanceController::class, 'approve']);
    });

    // بصمة الموظف (self-service)
    Route::prefix('punch')->group(function () {
        Route::get('today',        [PunchController::class, 'today']);
        Route::post('check-in',    [PunchController::class, 'checkIn']);
        Route::post('check-out',   [PunchController::class, 'checkOut']);
        Route::post('break-start', [PunchController::class, 'breakStart']);
        Route::post('break-end',   [PunchController::class, 'breakEnd']);
        Route::get('history',      [PunchController::class, 'history']);
    });

    // الإجازات
    Route::prefix('leave-requests')->group(function () {
        Route::get('/',                    [LeaveRequestController::class, 'index']);
        Route::get('export',               [LeaveRequestController::class, 'export']);
        Route::get('balances',             [LeaveRequestController::class, 'balances']);
        Route::post('/',                   [LeaveRequestController::class, 'store']);
        Route::patch('{id}/manager-approve',[LeaveRequestController::class, 'managerApprove']);
        Route::patch('{id}/manager-reject', [LeaveRequestController::class, 'managerReject']);
        Route::patch('{id}/manager-inquire',[LeaveRequestController::class, 'managerInquire']);
        Route::patch('{id}/hr-approve',    [LeaveRequestController::class, 'hrApprove']);
        Route::patch('{id}/hr-reject',     [LeaveRequestController::class, 'hrReject']);
        Route::patch('{id}/hr-inquire',    [LeaveRequestController::class, 'hrInquire']);
        Route::patch('{id}/clarify',       [LeaveRequestController::class, 'clarify']);
    });

    // الإذونات
    Route::prefix('permission-requests')->group(function () {
        Route::get('/',             [PermissionRequestController::class, 'index']);
        Route::post('/',            [PermissionRequestController::class, 'store']);
        Route::patch('{id}/approve', [PermissionRequestController::class, 'approve']);
        Route::patch('{id}/reject',  [PermissionRequestController::class, 'reject']);
        Route::patch('{id}/inquire', [PermissionRequestController::class, 'inquire']);
        Route::patch('{id}/clarify', [PermissionRequestController::class, 'clarify']);
    });

    // رسائل واتساب جماعية (ملاك / مهتمين)
    Route::prefix('broadcast')->middleware('can:broadcast.view')->controller(\App\Http\Controllers\API\BroadcastController::class)->group(function () {
        Route::get('recipients',                                   'recipients');
        Route::get('lists',                                        'lists');
        Route::post('lists',                                       'storeList');
        Route::put('lists/{list}',                                 'updateList');
        Route::delete('lists/{list}',                              'destroyList');
        Route::get('campaigns',                                    'campaigns');
        Route::post('campaigns',                                   'storeCampaign');
        Route::get('campaigns/{campaign}',                         'showCampaign');
        Route::patch('campaigns/{campaign}/recipients/{recipient}', 'updateRecipient');
        Route::delete('campaigns/{campaign}',                      'destroyCampaign');
        Route::patch('campaigns/{campaign}/auto',                  'autoSend');
    });
    Route::prefix('broadcast/gateway')->controller(\App\Http\Controllers\API\WaGatewayController::class)->group(function () {
        Route::get('/',         'show');
        Route::put('settings',  'updateSettings');
        Route::post('logout',   'logout');
        Route::post('token',    'regenerateToken');
        Route::get('download',  'download');
    });

    // إشعارات الجهاز (Web Push)
    Route::prefix('push')->group(function () {
        Route::post('subscribe',   [\App\Http\Controllers\API\PushController::class, 'subscribe']);
        Route::post('unsubscribe', [\App\Http\Controllers\API\PushController::class, 'unsubscribe']);
        Route::post('test',        [\App\Http\Controllers\API\PushController::class, 'test']);
    });

    // الإشعارات
    Route::prefix('notifications')->group(function () {
        Route::get('/',             [NotificationController::class, 'index']);
        Route::patch('read-all',    [NotificationController::class, 'markAllRead']);
        Route::delete('clear-all',  [NotificationController::class, 'clearAll']);
        Route::patch('{id}/read',   [NotificationController::class, 'markRead']);
        Route::delete('{id}',       [NotificationController::class, 'destroy']);
    });

    // ── LOOKUPS (CRUD) ───────────────────────────────────────
    Route::prefix('lookups')->group(function () {
        // المدن
        Route::get('cities',             [LookupController::class, 'citiesIndex']);
        Route::post('cities',            [LookupController::class, 'citiesStore']);
        Route::put('cities/{id}',        [LookupController::class, 'citiesUpdate']);
        Route::delete('cities/{id}',     [LookupController::class, 'citiesDestroy']);

        // الأحياء
        Route::get('cities/{cityId}/neighborhoods', [LookupController::class, 'neighborhoodsIndex']);
        Route::post('neighborhoods',                [LookupController::class, 'neighborhoodsStore']);
        Route::put('neighborhoods/{id}',            [LookupController::class, 'neighborhoodsUpdate']);
        Route::delete('neighborhoods/{id}',         [LookupController::class, 'neighborhoodsDestroy']);

        // أنواع العقارات
        Route::get('property-types',         [LookupController::class, 'propertyTypesIndex']);
        Route::post('property-types',        [LookupController::class, 'propertyTypesStore']);
        Route::put('property-types/{id}',    [LookupController::class, 'propertyTypesUpdate']);
        Route::delete('property-types/{id}', [LookupController::class, 'propertyTypesDestroy']);

        // تارجت بطاقات لوحتي: القراءة للكل، والتعديل للي معه الإعدادات
        Route::get('board-targets', [LookupController::class, 'boardTargetsIndex']);
        Route::put('board-targets', [LookupController::class, 'boardTargetsUpdate'])->middleware('can:settings.write');

        // درجات الاهتمام: القراءة للكل، والتعديل للي معه الإعدادات
        Route::get('interest-levels', [LookupController::class, 'interestLevelsIndex']);
        Route::middleware('can:settings.write')->group(function () {
            Route::post('interest-levels',        [LookupController::class, 'interestLevelsStore']);
            Route::put('interest-levels/order',   [LookupController::class, 'interestLevelsOrder']);
            Route::put('interest-levels/{id}',    [LookupController::class, 'interestLevelsUpdate'])->whereNumber('id');
            Route::delete('interest-levels/{id}', [LookupController::class, 'interestLevelsDestroy'])->whereNumber('id');
        });

        // تخصيص موظفي الأوبريشن لأنواع العقارات
        Route::get('operation-assignments',         [LookupController::class, 'operationAssignmentsIndex']);
        Route::post('operation-assignments',        [LookupController::class, 'operationAssignmentsStore']);
        Route::delete('operation-assignments/{id}', [LookupController::class, 'operationAssignmentsDestroy']);
        Route::get('specialist-assignments',         [LookupController::class, 'specialistAssignmentsIndex']);
        Route::post('specialist-assignments',        [LookupController::class, 'specialistAssignmentsStore']);
        Route::delete('specialist-assignments/{id}', [LookupController::class, 'specialistAssignmentsDestroy']);

        // الشفتات
        Route::get('shifts',         [LookupController::class, 'shiftsIndex']);
        Route::post('shifts',        [LookupController::class, 'shiftsStore']);
        Route::put('shifts/{id}',    [LookupController::class, 'shiftsUpdate']);
        Route::delete('shifts/{id}', [LookupController::class, 'shiftsDestroy']);

        // أنواع الإجازات
        Route::get('leave-types',         [LookupController::class, 'leaveTypesIndex']);
        Route::post('leave-types',        [LookupController::class, 'leaveTypesStore']);
        Route::put('leave-types/{id}',    [LookupController::class, 'leaveTypesUpdate']);
        Route::delete('leave-types/{id}', [LookupController::class, 'leaveTypesDestroy']);

        // إعدادات الدوام
        Route::get('attendance-settings', [LookupController::class, 'attendanceSettingsShow']);
        Route::put('attendance-settings', [LookupController::class, 'attendanceSettingsUpdate']);

        // مدد الإذونات
        Route::get('permission-durations',         [LookupController::class, 'permissionDurationsIndex']);
        Route::post('permission-durations',        [LookupController::class, 'permissionDurationsStore']);
        Route::put('permission-durations/{id}',    [LookupController::class, 'permissionDurationsUpdate']);
        Route::delete('permission-durations/{id}', [LookupController::class, 'permissionDurationsDestroy']);
    });
});
