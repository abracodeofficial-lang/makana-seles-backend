<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// سطر بسجل التواصل مع المالك — الكاتب والوقت بينحفظوا تلقائي
class OwnerUpdate extends Model
{
    public const CHANNELS = ['اتصال', 'واتساب'];

    protected $fillable = ['owner_id', 'employee_id', 'channel', 'body', 'next_follow_up_date'];

    protected $casts = ['next_follow_up_date' => 'date:Y-m-d'];

    public function owner(): BelongsTo    { return $this->belongsTo(Owner::class); }
    public function employee(): BelongsTo { return $this->belongsTo(Employee::class)->withTrashed(); }
}
