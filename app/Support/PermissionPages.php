<?php

namespace App\Support;

class PermissionPages
{
    // مصدر واحد لقائمة صفحات النظام القابلة للتحكم بصلاحياتها
    public static function all(): array
    {
        return [
            'properties'     => 'العقارات',
            'publishing'     => 'النشر',
            'marketing'      => 'التصميم والتسويق',
            'broadcast'      => 'رسائل واتساب',
            'owners'         => 'الملاك',
            'leads'          => 'المهتمون',
            'my_board'       => 'لوحتي',
            'owners_board'   => 'لوحتي (الملاك)',
            'employees'      => 'الموظفون',
            'attendance'     => 'الحضور والانصراف',
            'leave_requests' => 'الإجازات',
            'permissions'    => 'الإذونات',
            'salary'         => 'الرواتب',
            'reports'        => 'التقارير',
            'settings'       => 'الإعدادات',
            'notifications'  => 'الإشعارات',
            'roles'          => 'الأدوار والصلاحيات',
            'finance'        => 'المالية',
        ];
    }
}
