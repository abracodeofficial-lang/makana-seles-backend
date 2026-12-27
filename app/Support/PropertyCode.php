<?php

namespace App\Support;

use App\Models\{MarketingType, Property};
use Illuminate\Support\Facades\Cache;

// كود العقار (4 خانات) بيعطيه النظام حسب فئة العقارات، وما حدا بيكتبه:
// مشاريع = 7xxx، غيرها (ملاك أفراد / مزادات) = 12xx وبتكمّل 1300، وقبلها F إذا نوع التسويق "اتفاق مرن"
class PropertyCode
{
    public const FLEXIBLE = 'اتفاق مرن';

    // آخر كود مستخدم من الترقيم اليدوي القديم، والحد الأعلى
    private const PROJECT    = [7184, 7999];
    private const INDIVIDUAL = [1283, 6999];

    public static function next(int $marketingTypeId, ?string $agreement): string
    {
        $project = str_contains((string) MarketingType::find($marketingTypeId)?->name, 'مشاريع');
        [$last, $max] = $project ? self::PROJECT : self::INDIVIDUAL;

        // المحذوف كمان محسوب، حتى الكود ما يرجع لعقار تاني
        $used = Property::withTrashed()->whereNotNull('trial_property_code')->pluck('trial_property_code')
            ->map(fn($c) => (int) preg_replace('/\D+/', '', (string) $c))->flip();
        for ($n = $last + 1; $n <= $max; $n++) {
            if (!isset($used[$n])) return $project ? (string) $n : self::withFlag((string) $n, $agreement);
        }
        abort(422, 'خلصت أكواد هالفئة');
    }

    // كود الأفراد: الـ F بتلحق نوع التسويق والرقم ثابت. أي كود تاني بيضل زي ما هو
    public static function withFlag(string $code, ?string $agreement): string
    {
        if (!preg_match('/^F?\s*([1-6]\d{3})$/i', $code, $m)) return $code;
        return ($agreement === self::FLEXIBLE ? 'F' : '') . $m[1];
    }

    // حفظين بنفس اللحظة ما بياخدوا نفس الكود
    public static function locked(callable $fn)
    {
        return Cache::lock('property-code', 15)->block(8, $fn);
    }
}
