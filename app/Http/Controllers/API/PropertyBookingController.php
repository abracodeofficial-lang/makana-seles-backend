<?php

namespace App\Http\Controllers\API;

use App\Models\{Employee, Lead, OperationPropertyTypeAssignment, Property, PropertyBooking};
use App\Services\LeadRequestService;
use App\Support\Phone;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{Cache, DB, Storage};

// قسم "المالية" بالعقار: الحجز + بيانات استمارة الحجز. فيه رقم هوية العميل وصورتها، فكل الروابط محمية
// (booking.view: اللي بيعدّل العقارات أو عنده عرض المالية، booking.write: اللي بيعدّل العقارات)
class PropertyBookingController extends BaseController
{
    private const STAMP = 'company/booking-stamp';

    // GET /api/properties/{id}/booking
    public function show(int $id): JsonResponse
    {
        $p = Property::with(['propertyType:id,name', 'neighborhood:id,name'])->findOrFail($id);
        return $this->success([
            'booking'  => $this->present($this->current($id)),
            // بيانات العقار اللي بتنزل بالاستمارة
            'property' => [
                'code'         => $p->property_code,
                'type'         => $p->propertyType?->name,
                'neighborhood' => $p->neighborhood?->name,
                'deed_number'  => $p->deed_number,
                'area'         => $p->total_area_text ?: ($p->total_area ? (string) (float) $p->total_area : null),
                'listed_price' => $p->listed_price,
            ],
            'has_stamp' => Storage::disk('local')->exists(self::STAMP),
        ]);
    }

    // POST /api/properties/{id}/booking — إضافة الحجز أو تعديل الحالي
    public function save(Request $request, int $id): JsonResponse
    {
        $property = Property::findOrFail($id);
        $request->merge(['buyer_id_number' => Phone::strip($request->buyer_id_number)]);
        $data = $request->validate([
            'booking_date'          => 'required|date_format:Y-m-d',
            'booking_amount'        => 'required|numeric|gt:0|max:9999999999',
            'initial_sale_price'    => 'nullable|numeric|gt:0|max:9999999999',
            'buyer_id_number'       => 'nullable|digits:10',
            'payment_method'        => 'nullable|in:' . implode(',', PropertyBooking::PAYMENT_METHODS),
            'id_image'              => 'nullable|file|extensions:jpg,jpeg,png,webp|mimes:jpg,jpeg,png,webp|max:10240',
            'lead_id'               => 'nullable|integer|exists:leads,id,deleted_at,NULL',
            'customer_name'         => 'nullable|string|max:255',
            'customer_phone'        => 'required_without:lead_id|nullable|string|max:20',
            'operation_employee_id' => 'required_without:lead_id|nullable|exists:employees,id',
        ], [
            'booking_date.required'   => 'حدد تاريخ الحجز',
            'booking_amount.required' => 'اكتب مبلغ الحجز',
            'booking_amount.gt'       => 'مبلغ الحجز لازم يكون أكبر من صفر',
            'buyer_id_number.digits'  => 'رقم الهوية لازم يكون 10 أرقام',
            'customer_phone.required_without' => 'اختار العميل',
            'operation_employee_id.required_without' => 'اختار موظف الأوبريشن للعميل الجديد',
            'id_image.extensions'     => 'صورة الهوية لازم تكون JPG أو PNG أو WEBP',
            'id_image.mimes'          => 'صورة الهوية لازم تكون JPG أو PNG أو WEBP',
            'id_image.max'            => 'حجم صورة الهوية أكبر من 10MB',
            'id_image.uploaded'       => 'تعذّر رفع صورة الهوية، ممكن حجمها أكبر من المسموح على السيرفر',
        ]);
        if (!empty($data['initial_sale_price']) && $data['booking_amount'] > $data['initial_sale_price']) {
            return $this->error('مبلغ الحجز أكبر من سعر البيع', 422, ['booking_amount' => ['مبلغ الحجز أكبر من سعر البيع']]);
        }

        $name = trim((string) ($data['customer_name'] ?? ''));
        $path = $request->file('id_image')?->store("bookings/{$id}", 'local');
        $old  = null;
        try {
            $booking = Cache::lock('lead-phone', 15)->block(10, function () use ($data, $name, $property, $request, $path, &$old) {
                return DB::transaction(function () use ($data, $name, $property, $request, $path, &$old) {
                $lead = !empty($data['lead_id']) ? Lead::findOrFail($data['lead_id']) : null;
                if (blank($lead?->name) && $name === '') {
                    throw \Illuminate\Validation\ValidationException::withMessages(['customer_name' => 'اكتب اسم العميل']);
                }
                // رقم مسجّل بدون اسم: الاسم بينضاف لملفه. الاسم الموجود ما بينتغيّر من هون
                if ($lead && blank($lead->name)) $lead->update(['name' => $name]);
                $lead ??= $this->newCustomer($property, $name, $data, $request->user()->id);

                $booking = $this->current($property->id) ?? new PropertyBooking(['property_id' => $property->id, 'created_by' => $request->user()->id]);
                $booking->fill([
                    'lead_id'            => $lead->id,
                    'booking_date'       => $data['booking_date'],
                    'booking_amount'     => $data['booking_amount'],
                    'initial_sale_price' => $data['initial_sale_price'] ?? null,
                    'buyer_id_number'    => $data['buyer_id_number'] ?? null,
                    'payment_method'     => $data['payment_method'] ?? null,
                ]);
                // صورة هوية جديدة، أو العميل تغيّر: صورة العميل القديم ما بتضل على حجز غيره
                if ($path || ($booking->exists && $booking->isDirty('lead_id'))) {
                    $old = $booking->id_image_path;
                    $booking->id_image_path = $path;
                }
                $booking->save();
                return $booking;
                });
            });
        } catch (\Throwable $e) {
            if ($path) Storage::disk('local')->delete($path);
            throw $e;
        }
        if ($old) Storage::disk('local')->delete($old);

        return $this->success($this->present($booking->fresh()), 'تم حفظ الحجز');
    }

    // DELETE /api/properties/{id}/booking — إلغاء الحجز (بيضل بالمحذوفات)
    public function destroy(int $id): JsonResponse
    {
        $booking = $this->current($id);
        if (!$booking) return $this->error('ما في حجز على هاد العقار', 404);
        $booking->delete();
        return $this->success(null, 'تم إلغاء الحجز');
    }

    // GET /api/properties/{id}/booking/id-image
    public function idImage(int $id)
    {
        return $this->file($this->current($id)?->id_image_path, 'ما في صورة هوية');
    }

    // GET /api/properties/booking-customers?q=&property_id= — اختيار العميل بالاسم أو الجوال.
    // بدون بحث: المهتمين بهالعقار
    public function customers(Request $request): JsonResponse
    {
        $q   = trim((string) $request->query('q', ''));
        $key = Phone::key($q);
        $query = Lead::query()->select('id', 'name', 'phone', 'lead_code');
        if (mb_strlen($q) < 2) {
            $pid = $request->integer('property_id');
            if (!$pid) return $this->success(['items' => [], 'operations' => []]);
            $query->whereHas('requests', fn($r) => $r->where('property_id', $pid));
        } else {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q) . '%';
            $query->where(fn($w) => $w->where('name', 'like', $like)->orWhere('lead_code', 'like', $like)
                ->when(strlen($key) >= 3, fn($x) => $x->orWhere('phone', 'like', "%{$key}%")));
        }
        $items = $query->orderByDesc('id')->limit(15)->get();

        return $this->success([
            'items' => $items,
            // رقم كامل مش مسجّل: بنضيفه كعميل جديد، وكل عميل لازم إله أوبريشن
            'operations' => $items->isEmpty() && strlen($key) >= 8
                ? Employee::active()->whereIn('id', OperationPropertyTypeAssignment::pluck('employee_id'))->orderBy('full_name')->get(['id', 'full_name'])
                : [],
        ]);
    }

    // GET /api/properties/booking-stamp — ختم الشركة. محفوظ على السيرفر بس، لأن كود النظام مكشوف
    public function stamp()
    {
        return $this->file(self::STAMP, 'ما في ختم مرفوع');
    }

    // POST /api/properties/booking-stamp — الأدمن بيرفع الختم مرة وحدة
    public function saveStamp(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, 'رفع الختم للأدمن بس');
        $request->validate(['stamp' => 'required|file|extensions:jpg,jpeg,png,webp|mimes:jpg,jpeg,png,webp|max:5120'],
            ['stamp.*' => 'الختم لازم يكون صورة JPG أو PNG لحد 5MB']);
        Storage::disk('local')->putFileAs(dirname(self::STAMP), $request->file('stamp'), basename(self::STAMP));
        return $this->success(null, 'تم رفع الختم');
    }

    private function current(int $propertyId): ?PropertyBooking
    {
        return PropertyBooking::where('property_id', $propertyId)->latest('id')->first();
    }

    private function present(?PropertyBooking $b): ?array
    {
        if (!$b) return null;
        $b->load('lead:id,name,phone,lead_code');
        return $b->toArray() + ['has_id_image' => (bool) $b->id_image_path];
    }

    // عميل رقمه مش مسجّل: بينضاف للمهتمين ومعه طلب على هالعقار (وتكرار الرقم بيرفضه Lead)
    private function newCustomer(Property $property, string $name, array $data, int $by): Lead
    {
        $lead = Lead::create([
            'name' => $name, 'phone' => $data['customer_phone'], 'applicant_type' => 'مشتري', 'source' => 'مباشر',
            'property_type_id' => $property->property_type_id, 'operation_employee_id' => $data['operation_employee_id'],
            'request_status' => 'مفتوح', 'created_by' => $by,
        ]);
        $lead->properties()->sync([$property->id]);
        LeadRequestService::ensureRequests($lead);
        LeadRequestService::syncLead($lead);
        return $lead;
    }

    private function file(?string $path, string $missing)
    {
        abort_unless($path && Storage::disk('local')->exists($path), 404, $missing);
        return response()->file(Storage::disk('local')->path($path), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
