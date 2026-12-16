<?php

namespace App\Support;

class Phone
{
    // بيشيل كل المسافات (العادية والمخفية) وعلامات الاتجاه من الرقم
    public static function strip($value): ?string
    {
        if ($value === null) return null;
        $p = preg_replace('/[\s\x{00A0}\x{2000}-\x{200F}\x{202A}-\x{202F}\x{205F}\x{2066}-\x{2069}\x{3000}\x{FEFF}]+/u', '', (string) $value);
        return $p === '' ? null : $p;
    }
}
