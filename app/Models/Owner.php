<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class Owner extends Model
{
    use \App\Support\TracksDeletion;

    // أرقام الجوال والواتساب بتنحفظ بدون مسافات
    public function setPhoneAttribute($value): void    { $this->attributes['phone'] = \App\Support\Phone::strip($value); }
    public function setWhatsappAttribute($value): void { $this->attributes['whatsapp'] = \App\Support\Phone::strip($value); }

    // رحلة البيع: كل مرحلة وتفاصيلها
    public const STAGES   = ['تواصل' => [], 'موافقة' => ['مراجعة', 'مقبول', 'مرفوض'], 'إضافة' => ['عقد وساطة', 'اتفاق مرن']];
    public const STATUSES = ['مفتوح', 'مغلق'];

    protected $attributes = ['sale_stage' => 'تواصل', 'request_status' => 'مفتوح'];

    protected $fillable = [
        'property_type_id', 'marketing_type_id', 'neighborhood_id', 'sales_specialist_id', 'location_category', 'price_category',
        'area', 'map_url', 'ad_url', 'ad_source', 'sale_stage', 'sale_stage_detail', 'request_status',
        'owner_code', 'name', 'type', 'phone', 'whatsapp', 'email', 'city_id', 'address',
        'exclusive_status', 'brokerage_status', 'auction_status',
        'price_update_date', 'agreement_end_date', 'group',
        'photo_status', 'design_status', 'video_status', 'publishing_status',
        'sales_employee_owners_id', 'sales_employee_leads_id', 'created_by',
        'notes',
    ];

    protected $casts = [
        'area'               => 'float',
        'price_update_date'  => 'date',
        'agreement_end_date' => 'date',
        'follow_up_date'     => 'date:Y-m-d',
    ];

    public function city(): BelongsTo                { return $this->belongsTo(City::class)->withTrashed(); }
    public function neighborhood(): BelongsTo        { return $this->belongsTo(Neighborhood::class)->withTrashed(); }
    public function propertyType(): BelongsTo        { return $this->belongsTo(PropertyType::class)->withTrashed(); }
    public function marketingType(): BelongsTo       { return $this->belongsTo(MarketingType::class); }
    public function salesSpecialist(): BelongsTo     { return $this->belongsTo(Employee::class, 'sales_specialist_id'); }
    public function properties(): HasMany             { return $this->hasMany(Property::class); }
    public function updates(): HasMany                { return $this->hasMany(OwnerUpdate::class)->latest('id'); }
    public function salesEmployeeOwners(): BelongsTo  { return $this->belongsTo(Employee::class, 'sales_employee_owners_id'); }
    public function salesEmployeeLeads(): BelongsTo   { return $this->belongsTo(Employee::class, 'sales_employee_leads_id'); }
    public function createdBy(): BelongsTo            { return $this->belongsTo(Employee::class, 'created_by'); }

    public function getPropertiesCountAttribute(): int { return $this->properties()->count(); }

    public function isAgreementExpiringSoon(): bool
    {
        if (!$this->agreement_end_date) return false;
        return $this->agreement_end_date->diffInDays(now()) <= 7;
    }

    // انضاف عقار للمالك: الرحلة وصلت لمرحلة الإضافة لحالها
    public function propertyAdded(?string $agreement): void
    {
        $detail = $agreement ?: ($this->sale_stage === 'إضافة' ? $this->sale_stage_detail : null);
        $this->update(['sale_stage' => 'إضافة', 'sale_stage_detail' => $detail]);
    }

    // المرحلة بقيمة وحدة: "موافقة" أو "موافقة:مقبول" أو "إضافة:none" (بدون نوع تسويق)
    public function scopeAtStage($q, string $value)
    {
        [$stage, $detail] = array_pad(explode(':', $value, 2), 2, null);
        $q->where('sale_stage', $stage);
        return $detail === null ? $q : ($detail === 'none' ? $q->whereNull('sale_stage_detail') : $q->where('sale_stage_detail', $detail));
    }

    public function scopeByType($q, string $type)   { return $q->where('type', $type); }
    public function scopeByGroup($q, string $group) { return $q->where('group', $group); }

    // المالك المسجّل بنفس رقم التواصل (بأي صيغة للرقم)
    public static function withPhone($phone, ?int $except = null): ?self
    {
        $key = \App\Support\Phone::key($phone);
        if ($key === '') return null;
        $id = static::where('phone', 'like', '%' . substr($key, -2))->when($except, fn($q) => $q->whereKeyNot($except))
            ->pluck('phone', 'id')->search(fn($p) => \App\Support\Phone::key($p) === $key);
        return $id ? static::with('salesEmployeeOwners:id,full_name')->find($id) : null;
    }

    public function takenMessage(): string
    {
        $op = $this->salesEmployeeOwners?->short_name;
        return "رقم التواصل مسجّل من قبل: المالك {$this->owner_code}" . ($op ? " عند {$op}" : '');
    }

    protected static function booted(): void
    {
        // ممنوع تكرار رقم التواصل: بالإضافة، وبتغيير الرقم، وبالاسترجاع من المحذوفات
        $unique = function (Owner $owner) {
            $taken = static::withPhone($owner->phone, $owner->id);
            if ($taken) throw \Illuminate\Validation\ValidationException::withMessages(['phone' => $taken->takenMessage()]);
        };
        static::creating($unique);
        static::restoring($unique);
        static::updating(function (Owner $owner) use ($unique) {
            if (\App\Support\Phone::key($owner->phone) !== \App\Support\Phone::key($owner->getOriginal('phone'))) $unique($owner);
        });
        static::saving(function (Owner $owner) {
            $details = self::STAGES[$owner->sale_stage] ?? [];
            if (!in_array($owner->sale_stage_detail, $details, true)) $owner->sale_stage_detail = $owner->sale_stage === 'موافقة' ? 'مراجعة' : null;
        });
        static::creating(function (Owner $owner) {
            if (empty($owner->owner_code)) {
                $owner->owner_code = static::codeFromWhatsapp($owner->whatsapp ?: $owner->phone)
                    ?? \App\Support\SequentialCode::next(static::class, 'owner_code', 'OW-' . now()->year . '-');
            }
        });
    }

    // كود المالك = آخر 4 أرقام من رقم الواتساب (2442). إذا مستخدم: 2442-2، 2442-3...
    // (مع المحذوفين لأن الكود unique بالـDB)
    public static function codeFromWhatsapp(?string $number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $number);
        if (strlen($digits) < 4) return null;

        $base = substr($digits, -4);
        $code = $base;
        for ($i = 2; static::withTrashed()->where('owner_code', $code)->exists(); $i++) {
            $code = $base . '-' . $i;
        }
        return $code;
    }
}
