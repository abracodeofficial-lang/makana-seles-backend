<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

// طلب = مهتم × عقار — إله حالته ومرحلته ومسؤوليه وسجل تحديثاته الخاص
class LeadRequest extends Model
{
    use \App\Support\TracksDeletion;

    protected $fillable = [
        'lead_id', 'property_id', 'operation_employee_id', 'broker_employee_id',
        'operation_status', 'specialist_stage', 'agreed_amount', 'request_status',
        'follow_up_date', 'handed_over_at', 'handed_over_by', 'closed_at', 'created_by',
    ];

    protected $casts = [
        'follow_up_date' => 'date:Y-m-d',
        'handed_over_at' => 'datetime',
        'closed_at'      => 'datetime',
        'agreed_amount'  => 'decimal:2',
    ];

    public function lead(): BelongsTo              { return $this->belongsTo(Lead::class); }
    public function property(): BelongsTo          { return $this->belongsTo(Property::class)->withTrashed(); }
    public function operationEmployee(): BelongsTo { return $this->belongsTo(Employee::class, 'operation_employee_id')->withTrashed(); }
    public function brokerEmployee(): BelongsTo    { return $this->belongsTo(Employee::class, 'broker_employee_id')->withTrashed(); }
    public function handoverEmployee(): BelongsTo      { return $this->belongsTo(Employee::class, 'handed_over_by')->withTrashed(); }
    public function updates(): HasMany             { return $this->hasMany(LeadRequestUpdate::class)->latest()->latest('id'); }

    // الموظف اللي بينحسبله الشغل (new استقبل، handed سلّم، closed سكّر) — مش بالضرورة الأوبريشن الحالي
    public static function creditSql(string $what): string { return "COALESCE(credit_{$what}_op, operation_employee_id)"; }

    // طلبات كان إله شغل عليها كأوبريشن وانتقلت لغيره
    public function scopeWorkedBefore($q, int $id)
    {
        return $q->where(fn($w) => $w->whereNull('operation_employee_id')->orWhere('operation_employee_id', '!=', $id))
            ->where(fn($w) => $w->whereNull('broker_employee_id')->orWhere('broker_employee_id', '!=', $id))
            ->where(fn($w) => $w->where('credit_new_op', $id)->orWhere('credit_handed_op', $id)->orWhere('credit_closed_op', $id)
                ->orWhereIn('id', LeadRequestUpdate::where('employee_id', $id)->where('type', 'note')->select('lead_request_id')));
    }

    protected static function booted(): void
    {
        // الطلب المغلق ما إله متابعة
        static::saving(function (LeadRequest $r) {
            if ($r->request_status === 'مغلق') $r->follow_up_date = null;
        });

        // نقل الأوبريشن: اللي انعمل قبل النقل بيضل محسوب للي عمله (والأول بس بينحفظ لو انتقل أكتر من مرة)
        static::updating(function (LeadRequest $r) {
            if ($r->isDirty('closed_at')) $r->credit_closed_op = null; // إغلاق أو فتح جديد: بينحسب للأوبريشن الحالي
            $old = $r->getOriginal('operation_employee_id');
            if (!$old || !$r->isDirty('operation_employee_id')) return;
            $r->credit_new_op ??= $old;
            if ($r->getOriginal('handed_over_at')) $r->credit_handed_op ??= $old;
            if ($r->getOriginal('closed_at')) $r->credit_closed_op ??= $old;
        });
    }
}
