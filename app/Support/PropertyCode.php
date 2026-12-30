<?php

namespace App\Support;

use App\Models\{MarketingType, Property};
use Illuminate\Support\Facades\Cache;

// كود العقار (4 خانات) بيعطيه النظام حسب فئة العقارات، وما حدا بيكتبه إلا الهولد والعقار القديم من فورم المهتم:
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

    // كود مكتوب بالإيد (عقار هولد، أو عقار قديم من فورم المهتم): شكله حر، والشرط إنه مش موجود
    public const TYPED_RULES    = ['required', 'string', 'max:30', 'regex:/^[\p{L}\p{N}][\p{L}\p{N} _\/-]*$/u'];
    public const TYPED_MESSAGES = [
        'property_code.required' => 'اكتب كود العقار', 'property_code.max' => 'الكود طويل (30 حرف كحد أقصى)',
        'property_code.regex' => 'الكود بيقبل حروف وأرقام و - _ / بس',
    ];

    public static function typed(?string $code): string
    {
        $code = strtr((string) $code, array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9)));
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $code)));
    }

    // 7190 وF7190 نفس العقار، والمحذوف كوده محجوز، والكود القديم لعقار تبدّل كوده محسوب كمان
    public static function assertFree(string $code, ?int $exceptId = null): void
    {
        $same = array_map('mb_strtolower', preg_match('/^F?(\d{4})$/i', $code, $m) ? [$m[1], 'F' . $m[1]] : [$code]);
        $in   = implode(',', array_fill(0, count($same), '?'));
        $taken = Property::withTrashed()->with(['propertyType:id,name', 'neighborhood:id,name'])
            ->where(fn($q) => $q->whereRaw("LOWER(property_code) IN ($in)", $same)->orWhereRaw("LOWER(legacy_property_code) IN ($in)", $same))
            ->when($exceptId, fn($q) => $q->where('id', '!=', $exceptId))->orderBy('deleted_at')->first();
        if (!$taken) return;
        $about = $taken->trashed() ? 'لعقار محذوف' : implode(' · ', array_filter([$taken->propertyType?->name, $taken->neighborhood?->name]));
        $now   = in_array(mb_strtolower($taken->property_code), $same, true) ? '' : " وكوده هلق {$taken->property_code}";
        throw \Illuminate\Validation\ValidationException::withMessages(['property_code' => "الكود $code موجود" . ($about ? " ($about)" : '') . $now]);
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
