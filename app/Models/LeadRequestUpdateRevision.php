<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// نسخة سابقة من تحديث انعدّل — مين عدّل ووقتيش وشو كان النص قبل
class LeadRequestUpdateRevision extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['lead_request_update_id', 'body', 'channel', 'next_follow_up_date', 'edited_by', 'created_at'];

    protected $casts = ['next_follow_up_date' => 'date:Y-m-d'];

    public function editor(): BelongsTo { return $this->belongsTo(Employee::class, 'edited_by')->withTrashed(); }
}
