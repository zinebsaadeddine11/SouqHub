<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);

        return response()->json(DB::table('addresses')->where('user_id', $request->user()->id)->orderByDesc('is_default')->orderByDesc('id')->get());
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate(['full_name' => 'required|string|max:120', 'phone' => 'required|string|max:30',
            'address_line' => 'required|string|max:255', 'city' => 'required|string|max:100', 'postal_code' => 'nullable|string|max:20', 'is_default' => 'sometimes|boolean']);
        $id = DB::transaction(function () use ($request, $data): int {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $first = ! DB::table('addresses')->where('user_id', $request->user()->id)->exists();
            $default = $first || ($data['is_default'] ?? false);
            if ($default) {
                DB::table('addresses')->where('user_id', $request->user()->id)->update(['is_default' => false]);
            }

            return DB::table('addresses')->insertGetId(['user_id' => $request->user()->id, 'full_name' => $data['full_name'],
                'phone' => $data['phone'], 'address_line' => $data['address_line'], 'city' => $data['city'],
                'postal_code' => $data['postal_code'] ?? null, 'is_default' => $default, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate(['full_name' => 'required|string|max:120', 'phone' => 'required|string|max:30',
            'address_line' => 'required|string|max:255', 'city' => 'required|string|max:100', 'postal_code' => 'nullable|string|max:20']);
        $address = DB::table('addresses')->where('id', $id)->where('user_id', $request->user()->id)->first();
        abort_unless($address, 404);
        DB::table('addresses')->where('id', $id)->where('user_id', $request->user()->id)->update($data + ['updated_at' => now()]);

        return response()->json(['status' => 'updated']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $deleted = DB::table('addresses')->where('id', $id)->where('user_id', $request->user()->id)->delete();
        abort_unless($deleted, 404);

        return response()->json(['status' => 'deleted']);
    }
}
