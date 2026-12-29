<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// حجز عقار لعميل — آخر حجز مش ملغي هو الحجز الحالي
class PropertyBooking extends Model
{
    use \App\Support\TracksDeletion;

    public const PAYMENT_METHODS = ['كاش', 'تحويل بنكي', 'شيك', 'شبكة'];

    protected $fillable = ['property_id', 'lead_id', 'booking_date', 'booking_amount', 'buyer_id_number', 'initial_sale_price', 'payment_method', 'id_image_path', 'created_by'];
    // مسار صورة الهوية ما بيطلع بأي رد: الصورة بتنفتح من رابط محمي بالصلاحية بس
    protected $hidden  = ['id_image_path', 'deleted_by'];
    protected $casts   = ['booking_date' => 'date:Y-m-d', 'booking_amount' => 'float', 'initial_sale_price' => 'float'];

    public function property(): BelongsTo { return $this->belongsTo(Property::class)->withTrashed(); }
    public function lead(): BelongsTo     { return $this->belongsTo(Lead::class)->withTrashed(); }
}
