<?php

namespace App\Support;

class Phone
{
    // بيشيل كل المسافات (العادية والمخفية) وعلامات الاتجاه من الرقم
    public static function strip($value): ?string
    {
        if ($value === null) return null;
        $p = preg_replace('/[\s\x{00A0}\x{2000}-\x{200F}\x{202A}-\x{202F}\x{205F}\x{2066}-\x{2069}\x{3000}\x{FEFF}]+/u', '', (string) $value);
        // أرقام عربية ← إنجليزية
        $p = strtr($p, array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), array_merge(range(0, 9), range(0, 9))));
        return $p === '' ? null : $p;
    }

    // نفس الرقم بأي صيغة (05.. أو 5.. أو 966.. أو +966 05..) بيطلع نفس المفتاح — للمقارنة بس
    public static function key($value): string
    {
        $d = ltrim(preg_replace('/\D+/', '', (string) self::strip($value)), '0');
        return strlen($d) > 9 && str_starts_with($d, '966') ? ltrim(substr($d, 3), '0') : $d;
    }
}
