<?php

namespace App\Support;

// المصدر الوحيد لفئات السعر بكل النظام (العقارات، المهتمين، الملاك، لوحتي).
// الواجهة بتقرأها من GET /api/lookup/price-categories
class PriceCategories
{
    public const LABELS = ['lt4' => 'أقل من 4M', '4to10' => 'بين 4M-10M', 'gt10' => 'أعلى من 10M'];

    public static function labels(): array
    {
        return array_values(self::LABELS);
    }

    public static function forPrice(float $price): string
    {
        return self::LABELS[$price < 4_000_000 ? 'lt4' : ($price <= 10_000_000 ? '4to10' : 'gt10')];
    }

    // فئة العقار: اللي اختارها الموظف بالفورم، وإذا فاضية بتنحسب من السعر.
    // سعر أقل من 100 ألف = سعر المتر (الأراضي)، فبينضرب بالمساحة
    private const VALUE = '(CASE WHEN listed_price < 100000 THEN listed_price * COALESCE(total_area, 0) ELSE listed_price END)';

    // نفس حسبة apply لعقار واحد
    public static function forProperty(\App\Models\Property $p): string
    {
        if (in_array($p->price_category, self::labels(), true)) return $p->price_category;
        $price = (float) $p->listed_price;
        return self::forPrice($price < 100_000 ? $price * (float) $p->total_area : $price);
    }

    public static function apply($query, ?string $range)
    {
        $cond = ['lt4' => ' > 0 AND ' . self::VALUE . ' < 4000000', '4to10' => ' BETWEEN 4000000 AND 10000000', 'gt10' => ' > 10000000'][$range] ?? null;
        if (!$cond) return $query;

        return $query->where(fn($q) => $q->where('price_category', self::LABELS[$range])
            ->orWhere(fn($w) => $w->where(fn($n) => $n->whereNull('price_category')->orWhereNotIn('price_category', self::labels()))
                ->whereRaw(self::VALUE . $cond)));
    }
}
