<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// درجات اهتمام المهتمين — بتتعدّل من الإعدادات. المهتم محفوظ عليه الاسم (leads.update_status)
class InterestLevel extends Model
{
    public const COLORS = ['green', 'blue', 'purple', 'amber', 'teal', 'red', 'gray'];

    protected $fillable = ['name', 'color', 'sort_order', 'is_active', 'target_percent'];
    protected $casts    = ['is_active' => 'boolean', 'sort_order' => 'integer', 'target_percent' => 'integer'];

    public function scopeSorted($q) { return $q->orderBy('sort_order')->orderBy('id'); }

    // اسم درجة النظام الحالي، حتى لو تغيّر من الإعدادات
    public static function named(string $key): ?string { return static::where('key', $key)->value('name'); }

    // المسموح اختياره: الظاهرة + القيمة الحالية للمهتم (ممكن تكون مخفية)
    public static function allowed(?string $current = null): array
    {
        return static::where('is_active', true)->pluck('name')->when($current, fn($c) => $c->push($current))->all();
    }
}
