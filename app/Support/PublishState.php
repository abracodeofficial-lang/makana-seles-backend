<?php

namespace App\Support;

use App\Models\Property;
use App\Models\PropertyPublication;

// تصنيف نشر العقار: الموظف بيرسل ← المدير بيراجع ← منشور أو مرفوض
class PublishState
{
    public const REVIEW = 'ready_for_publish', PUBLISHED = 'in_publishing', REJECTED = 'returned', NONE = 'draft';

    public const STATES = [
        'review'    => ['label' => 'قيد المراجعة للنشر', 'workflow' => self::REVIEW],
        'published' => ['label' => 'منشور',              'workflow' => self::PUBLISHED],
        'rejected'  => ['label' => 'مرفوض النشر',        'workflow' => self::REJECTED],
        'none'      => ['label' => 'ما انبعت للمراجعة',  'workflow' => self::NONE],
    ];

    public static function apply($query, ?string $key)
    {
        if ($key && isset(self::STATES[$key])) $query->where('workflow_status', self::STATES[$key]['workflow']);
        return $query;
    }

    // note = وين وصل النشر الفعلي على الموقع بعد الموافقة (فاضي = الإعلان منشور فعلاً)
    public static function of(Property $property): array
    {
        $key  = collect(self::STATES)->search(fn($s) => $s['workflow'] === $property->workflow_status) ?: 'none';
        $note = null;

        if ($key === 'published') {
            $site = $property->publications->firstWhere('platform', 'wordpress');
            $note = match ($site?->shownStatus()) {
                PropertyPublication::MOCK        => 'تمت الموافقة — بانتظار ربط الموقع',
                PropertyPublication::QUEUED, PropertyPublication::PUBLISHING, PropertyPublication::PENDING => 'جاري النشر على الموقع',
                PropertyPublication::FAILED      => 'تمت الموافقة — فشل النشر على الموقع',
                PropertyPublication::UNPUBLISHED => 'النشر موقوف',
                default                          => null,
            };
        }

        return ['key' => $key, 'label' => self::STATES[$key]['label'], 'note' => $note];
    }

    public static function attach(iterable $properties): void
    {
        foreach ($properties as $p) $p->setAttribute('publish_state', self::of($p))->makeHidden('publications');
    }
}
