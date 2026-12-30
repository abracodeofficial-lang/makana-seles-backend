<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};


// ============================================================
// VISIT
// ============================================================
class Visit extends Model
{
    // انتهت: ما بتنحسب قادمة ولا متأخرة
    public const CLOSED = ['تمت', 'لم تتم', 'ملغية'];

    protected $fillable = [
        'visit_code', 'lead_id', 'property_id', 'location',
        'detailed_address', 'visit_date', 'visit_time',
        'assigned_employee_id', 'status', 'notes',
        'booking_sent_at', 'location_sent_at', 'result_by_id', 'result_at',
    ];

    protected $casts = [
        'visit_date' => 'date',
        'visit_time' => 'datetime:H:i',
        'booking_sent_at'  => 'datetime',
        'location_sent_at' => 'datetime',
        'result_at'        => 'datetime',
    ];

    // ---- Relations ----
    public function lead(): BelongsTo     { return $this->belongsTo(Lead::class); }
    public function property(): BelongsTo { return $this->belongsTo(Property::class); }
    public function assignedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }

    // مين حدد إذا تمت الزيارة أو لا
    public function resultBy(): BelongsTo { return $this->belongsTo(Employee::class, 'result_by_id'); }

    // "2026-12-30 الساعة 16:30"
    public function getWhenAttribute(): string
    {
        return $this->visit_date->toDateString() . ($this->visit_time ? ' الساعة ' . $this->visit_time->format('H:i') : '');
    }

    // الحجز اكتمل: تأكد وانبعت الحجز واللوكيشن للعميل (اللوكيشن بس إذا العقار عليه رابط موقع)، أو الزيارة تمت
    public function bookingComplete(): bool
    {
        return $this->status === 'تمت' || ($this->status === 'مؤكدة' && $this->booking_sent_at
            && ($this->location_sent_at || !$this->property?->map_url));
    }

    // ---- Scopes ----
    public function scopeToday($q)    { return $q->whereDate('visit_date', today()); }
    public function scopeUpcoming($q) { return $q->whereDate('visit_date', '>=', today()); }
    public function scopeConfirmed($q){ return $q->where('status', 'مؤكدة'); }

    // ---- Auto-generate code ----
    protected static function booted(): void
    {
        static::creating(function (Visit $visit) {
            if (empty($visit->visit_code)) {
                $year  = now()->year;
                $visit->visit_code = \App\Support\SequentialCode::next(static::class, 'visit_code', 'V-' . $year . '-');
            }
        });
    }
}
