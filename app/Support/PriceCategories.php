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

    // فلترة العقارات حسب السعر المعروض
    public static function apply($query, ?string $range)
    {
        return match ($range) {
            'lt4'   => $query->where('listed_price', '<', 4_000_000),
            '4to10' => $query->whereBetween('listed_price', [4_000_000, 10_000_000]),
            'gt10'  => $query->where('listed_price', '>', 10_000_000),
            default => $query,
        };
    }
}
