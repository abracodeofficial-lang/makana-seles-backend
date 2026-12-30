<?php

namespace App\Support;

use App\Models\{MarketingType, Property, PropertyType};
use Illuminate\Support\Facades\Cache;

// كود العقار (4 خانات) بيعطيه النظام حسب فئة العقارات، وما حدا بيكتبه:
// مشاريع = 7xxx، غيرها (ملاك أفراد / مزادات) = 12xx وبتكمّل 1300، وقبل الاثنين F إذا نوع التسويق "اتفاق مرن"
class PropertyCode
{
    public const FLEXIBLE = 'اتفاق مرن';

    // آخر كود مستخدم من الترقيم اليدوي القديم، والحد الأعلى
    private const PROJECT    = [7184, 7999];
    private const INDIVIDUAL = [1283, 6999];

    public static function next(int $marketingTypeId, ?string $agreement): string
    {
        return self::pick(str_contains((string) MarketingType::find($marketingTypeId)?->name, 'مشاريع'), $agreement);
    }

    // قبل ما تتحدد الفئة: أرض وعمارة = أفراد (12xx)، والباقي (فلل، أدوار، شقق...) = مشاريع (7xxx)
    public static function nextForType(int $propertyTypeId, ?string $agreement): string
    {
        return self::pick(!preg_match('/^(أرض|ارض|أراضي|عمار)/u', trim((string) PropertyType::find($propertyTypeId)?->name)), $agreement);
    }

    private static function pick(bool $project, ?string $agreement): string
    {
        [$last, $max] = $project ? self::PROJECT : self::INDIVIDUAL;

        // المحذوف كمان محسوب، حتى الكود ما يرجع لعقار تاني
        $used = Property::withTrashed()->where('property_code', 'not like', 'RE-%')->pluck('property_code')
            ->map(fn($c) => (int) preg_replace('/\D+/', '', (string) $c))->flip();
        for ($n = $last + 1; $n <= $max; $n++) {
            if (!isset($used[$n])) return self::withFlag((string) $n, $agreement);
        }
        abort(422, 'خلصت أكواد هالفئة');
    }

    // على القاعدة؟ (القديم RE-2026-xxx لأ)
    public static function valid(?string $code): bool
    {
        return (bool) preg_match('/^F?[1-7]\d{3}$/', (string) $code);
    }

    // الـ F بتلحق نوع التسويق والرقم ثابت. أي كود تاني بيضل زي ما هو
    public static function withFlag(string $code, ?string $agreement): string
    {
        if (!preg_match('/^F?\s*([1-7]\d{3})$/i', $code, $m)) return $code;
        return ($agreement === self::FLEXIBLE ? 'F' : '') . $m[1];
    }

    // حفظين بنفس اللحظة ما بياخدوا نفس الكود
    public static function locked(callable $fn)
    {
        return Cache::lock('property-code', 15)->block(8, $fn);
    }

    // الوصف المولّد فيه الكود: بيلحق الكود النهائي اللي انحفظ (وصف مكتوب بالإيد ما بينلمس)
    public static function inDescription(?string $html, ?string $code): ?string
    {
        if (!$html || !$code || !str_contains($html, 'من مكانة العقارية اخترنا لك هذه الفرصة')) return $html;
        return preg_replace('/(كود\s+)F?[1-7]\d{3}(?!\d)/u', '${1}' . $code, $html) ?? $html;
    }
}
