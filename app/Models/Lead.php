<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, BelongsToMany, HasMany};

class Lead extends Model
{
    use \App\Support\TracksDeletion;

    // رقم الجوال بينحفظ بدون مسافات
    public function setPhoneAttribute($value): void { $this->attributes['phone'] = \App\Support\Phone::strip($value); }

    protected $fillable = [
        'lead_code', 'name', 'phone',
        'applicant_type', 'source',
        'property_type_id', 'direction', 'city_id', 'neighborhood_id',
        'offered_price', 'budget', 'price_category', 'is_available',
        'classification', 'seriousness_level', 'purchase_goal', 'payment_method_id',
        'operation_employee_id', 'broker_employee_id', 'created_by',
        'operation_status', 'specialist_stage', 'assigned_to_specialist_at', 'agreed_amount',
        'request_status', 'update_status', 'update_date', 'update_notes',
        'follow_up_date', 'visit_date', 'visit_coordinated', 'visit_status',
    ];

    // تواريخ قبل النقل — للرجوع إلها بقاعدة البيانات بس
    protected $hidden = ['legacy_created_at', 'trial_added_date'];

    protected $casts = [
        'is_available'              => 'boolean',
        'visit_coordinated'         => 'boolean',
        'update_date'               => 'date',
        'follow_up_date'            => 'date',
        'visit_date'                => 'date',
        'assigned_to_specialist_at' => 'datetime',
        'budget'                    => 'decimal:2',
        'offered_price'             => 'decimal:2',
        'agreed_amount'             => 'decimal:2',
    ];

    // مسار مراحل الأخصائي — للعرض والترتيب بالواجهة فقط، التقدم مرن وليس إجبارياً
    public const SPECIALIST_STAGES = ['معلومات واستفسارات', 'زيارة', 'تفاهم وتفاوض', 'حجز', 'بيع'];
    // كل مرحلة بالرحلة ودرجة الاهتمام اللي بتتبعها (مفتاح الدرجة بالإعدادات)
    public const STAGE_LEVELS      = ['معلومات واستفسارات' => 'inquiry', 'زيارة' => 'initial', 'تفاهم وتفاوض' => 'high', 'حجز' => 'booked', 'بيع' => 'sold'];
    public const DEAL_STAGES       = ['حجز', 'بيع']; // وصلت لصفقة
    public const OPERATION_STATUSES = ['يبغى تواصل هاتفي', 'عنده استفسارات أكثر', 'اهتمام مبدئي'];

    public function propertyType(): BelongsTo      { return $this->belongsTo(PropertyType::class)->withTrashed(); }
    public function city(): BelongsTo              { return $this->belongsTo(City::class)->withTrashed(); }
    public function neighborhood(): BelongsTo      { return $this->belongsTo(Neighborhood::class)->withTrashed(); }
    public function paymentMethod(): BelongsTo     { return $this->belongsTo(PaymentMethod::class); }
    public function operationEmployee(): BelongsTo { return $this->belongsTo(Employee::class, 'operation_employee_id'); }
    public function brokerEmployee(): BelongsTo    { return $this->belongsTo(Employee::class, 'broker_employee_id'); }
    public function createdBy(): BelongsTo         { return $this->belongsTo(Employee::class, 'created_by'); }
    public function visits(): HasMany              { return $this->hasMany(Visit::class); }
    public function properties(): BelongsToMany    { return $this->belongsToMany(Property::class)->withTimestamps(); }
    public function requests(): HasMany            { return $this->hasMany(LeadRequest::class)->orderBy('id'); }

    public function getFollowUpStatusAttribute(): string
    {
        if (!$this->follow_up_date) return '-';
        $today    = now()->startOfDay();
        $followUp = $this->follow_up_date->startOfDay();
        if ($followUp->eq($today)) return 'اليوم';
        if ($followUp->gt($today)) return 'قادم';
        return 'متأخر';
    }

    public function getLastVisitAttribute(): ?Visit
    {
        return $this->visits()->latest('visit_date')->first();
    }

    // مهتمين الموظف: هو الأوبريشن على المهتم أو على أي طلب من طلباته، أو الطلب مسلّم إله
    public function scopeVisibleTo($q, ?Employee $u)
    {
        if (!$u?->ownLeadsOnly()) return $q;
        return $q->where(fn($w) => $w->where('leads.operation_employee_id', $u->id)
            ->orWhereHas('requests', fn($r) => $r->where(fn($x) => $x->where('operation_employee_id', $u->id)->orWhere('broker_employee_id', $u->id))));
    }
    public function scopeOpen($q)            { return $q->where('request_status', 'مفتوح'); }
    public function scopeSeriousOnly($q)     { return $q->where('classification', 'جاد'); }
    public function scopeFollowUpToday($q)   { return $q->whereDate('follow_up_date', today()); }
    public function scopeOverdue($q)
    {
        return $q->where('request_status', 'مفتوح')->whereDate('follow_up_date', '<', today());
    }

    // مهتم تاني بنفس الرقم (بأي صيغة انكتب)
    public static function withPhone($phone, ?int $except = null): ?self
    {
        $key = \App\Support\Phone::key($phone);
        if ($key === '') return null;
        // آخر رقمين متلاصقين دايماً محفوظات زي ما هن، والمقارنة الدقيقة بالمفتاح
        $id = static::where('phone', 'like', '%' . substr($key, -2))->when($except, fn($q) => $q->whereKeyNot($except))
            ->pluck('phone', 'id')->search(fn($p) => \App\Support\Phone::key($p) === $key);
        return $id ? static::with('operationEmployee:id,full_name')->find($id) : null;
    }

    public function takenMessage(): string
    {
        $op = $this->operationEmployee?->short_name;
        return "رقم التواصل مسجّل من قبل: المهتم {$this->lead_code}" . ($op ? " عند {$op}" : '');
    }

    protected static function booted(): void
    {
        // ممنوع تكرار رقم التواصل: بالإضافة، وبتغيير الرقم، وبالاسترجاع من المحذوفات
        $unique = function (Lead $lead) {
            $taken = static::withPhone($lead->phone, $lead->id);
            if ($taken) throw \Illuminate\Validation\ValidationException::withMessages(['phone' => $taken->takenMessage()]);
        };
        static::creating($unique);
        static::restoring($unique);
        static::updating(function (Lead $lead) use ($unique) {
            if (\App\Support\Phone::key($lead->phone) !== \App\Support\Phone::key($lead->getOriginal('phone'))) $unique($lead);
        });
        static::creating(function (Lead $lead) {
            $lead->update_status ??= InterestLevel::named('inquiry');
            if (empty($lead->lead_code)) {
                $year  = now()->year;
                $lead->lead_code = \App\Support\SequentialCode::next(static::class, 'lead_code', 'INT-' . $year . '-');
            }
        });

        // الطلب المغلق ما إله متابعة
        static::saving(function (Lead $lead) {
            if ($lead->request_status === 'مغلق') $lead->follow_up_date = null;
        });
    }
}
