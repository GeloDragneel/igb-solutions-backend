<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Setup → Courier (m_courier: id, client_id, code, description, timestamp) */
class CourierController extends SalesController
{
    const T = 'm_courier';

    /* GET /api/couriers */
    public function index(Request $request)
    {
        $cid = $this->addedByFor($request);
        if (!$cid) return response()->json([]);
        return response()->json(DB::table(self::T)->where('client_id', $cid)
            ->orderBy('code')->orderBy('description')->get(['id', 'code', 'description', 'timestamp']));
    }

    private function rules(int $cid, ?int $id = null): array
    {
        return [
            'code' => ['nullable', 'string', 'max:30', Rule::unique(self::T, 'code')->where(fn ($q) => $q->where('client_id', $cid))->ignore($id)],
            'description' => ['required', 'string', 'max:150', Rule::unique(self::T, 'description')->where(fn ($q) => $q->where('client_id', $cid))->ignore($id)],
        ];
    }

    private const MSG = [
        'description.required' => 'Description is required',
        'description.unique' => 'This courier already exists.',
        'code.unique' => 'This code is already used.',
    ];

    /* POST /api/couriers */
    public function store(Request $request)
    {
        $cid = $this->addedByFor($request);
        if (!$cid) return response()->json(['message' => 'No client account selected.'], 422);
        $d = $request->validate($this->rules($cid), self::MSG);
        $id = DB::table(self::T)->insertGetId([
            'client_id' => $cid,
            'code' => trim($d['code'] ?? '') ?: null,
            'description' => trim($d['description']),
            'timestamp' => now(),
        ]);
        return response()->json(['id' => $id, 'message' => 'Courier successfully saved']);
    }

    /* PUT /api/couriers/{id} */
    public function update(Request $request, int $id)
    {
        $cid = $this->addedByFor($request);
        if (!DB::table(self::T)->where('client_id', $cid)->where('id', $id)->exists()) return response()->json(['message' => 'Courier not found.'], 404);
        $d = $request->validate($this->rules($cid, $id), self::MSG);
        DB::table(self::T)->where('id', $id)->update([
            'code' => trim($d['code'] ?? '') ?: null,
            'description' => trim($d['description']),
            'timestamp' => now(),
        ]);
        return response()->json(['message' => 'Courier successfully saved']);
    }

    /* DELETE /api/couriers/{id} */
    public function destroy(Request $request, int $id)
    {
        $cid = $this->addedByFor($request);
        $n = DB::table(self::T)->where('client_id', $cid)->where('id', $id)->delete();
        return $n ? response()->json(['message' => 'Courier successfully deleted']) : response()->json(['message' => 'Courier not found.'], 404);
    }
}
