<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

// سطر بسجل تحديثات الطلب — الكاتب والوقت محفوظين، والتعديل بيحفظ النسخة القديمة
class LeadRequestUpdate extends Model
{
    public const CHANNELS = ['اتصال', 'واتساب', 'زيارة', 'ملاحظة داخلية'];

    protected $fillable = ['lead_request_id', 'employee_id', 'type', 'channel', 'body', 'next_follow_up_date', 'edited_by', 'edited_at'];

    protected $casts = [
        'next_follow_up_date' => 'date:Y-m-d',
        'edited_at'           => 'datetime',
    ];

    public function request(): BelongsTo   { return $this->belongsTo(LeadRequest::class, 'lead_request_id'); }
    public function employee(): BelongsTo  { return $this->belongsTo(Employee::class)->withTrashed(); }
    public function editor(): BelongsTo    { return $this->belongsTo(Employee::class, 'edited_by')->withTrashed(); }
    public function revisions(): HasMany   { return $this->hasMany(LeadRequestUpdateRevision::class)->latest('id'); }
}
