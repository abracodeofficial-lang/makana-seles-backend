<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// أهداف بطاقات لوحتي (نسبة من طلبات الموظف). open: حد أعلى للمفتوح، والباقي حد أدنى. فاضي = بدون تلوين
class BoardTarget extends Model
{
    public const KEYS = ['open', 'initial', 'search', 'handed', 'sold',
        'owner_contact', 'owner_approval', 'owner_added']; // لوحتي (الملاك): نسبة من عدد الملاك، حد أدنى

    protected $fillable = ['key', 'percent'];
    protected $casts    = ['percent' => 'float'];

    public static function values(): array
    {
        $all = static::all()->pluck('percent', 'key');
        return collect(self::KEYS)->mapWithKeys(fn($k) => [$k => $all[$k] ?? null])->all();
    }
}
