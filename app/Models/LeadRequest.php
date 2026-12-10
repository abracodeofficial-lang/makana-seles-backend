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

    protected static function booted(): void
    {
        // الطلب المغلق ما إله متابعة
        static::saving(function (LeadRequest $r) {
            if ($r->request_status === 'مغلق') $r->follow_up_date = null;
        });
    }
}
