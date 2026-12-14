<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// إعدادات أتمتة المتابعة (سطر واحد)
class LeadFollowupSetting extends Model
{
    protected $fillable = ['digest_enabled', 'alert_enabled', 'send_time', 'overdue_days', 'last_digest_on', 'last_alert_on'];
    protected $casts    = [
        'digest_enabled' => 'boolean',
        'alert_enabled'  => 'boolean',
        'overdue_days'   => 'integer',
        'last_digest_on' => 'date:Y-m-d',
        'last_alert_on'  => 'date:Y-m-d',
    ];

    public static function current(): self
    {
        return static::firstOrCreate([]);
    }
}
