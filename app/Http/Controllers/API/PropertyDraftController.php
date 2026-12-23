<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\PropertyDraft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

// مسودات العقارات: بتنحفظ مثل ما هي بدون شروط، والشروط كلها عند إضافة العقار.
// مشتركة بين كل اللي معهم صلاحية تعديل العقارات (can:property.write بالراوت)
class PropertyDraftController extends Controller
{
    private const MAX_BYTES = 100_000;

    public function index(): JsonResponse
    {
        $drafts = PropertyDraft::with('creator:id,full_name')->latest('updated_at')->latest('id')->get();
        $owners = Owner::whereIn('id', $drafts->pluck('data.owner_id')->filter()->unique())->get(['id', 'name', 'phone'])->keyBy('id');

        return response()->json(['data' => $drafts->map(fn($d) => [
            'id'         => $d->id,
            'data'       => $d->data,
            'owner'      => $owners->get($d->data['owner_id'] ?? null),
            'created_by' => $d->creator?->full_name,
            'updated_at' => $d->updated_at,
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $draft = PropertyDraft::create([
            'data' => $this->payload($request), 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
        ]);

        return response()->json(['data' => ['id' => $draft->id]], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $draft = PropertyDraft::findOrFail($id);
        $draft->update(['data' => $this->payload($request), 'updated_by' => $request->user()->id]);

        return response()->json(['data' => ['id' => $draft->id]]);
    }

    public function destroy(int $id): JsonResponse
    {
        PropertyDraft::findOrFail($id)->delete();

        return response()->json(['message' => 'تم حذف المسودة']);
    }

    private function payload(Request $request): array
    {
        $data = $request->validate(['data' => 'required|array'])['data'];
        if (strlen(json_encode($data)) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['data' => 'المسودة كبيرة كتير']);
        }

        return $data;
    }
}
