<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CarrierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CarrierWebhookController extends Controller
{
    public function __invoke(Request $request, CarrierService $carrier): JsonResponse
    {
        $event = $request->validate([
            'event_id' => 'required|string|max:190',
            'sub_order_id' => 'required|integer|min:1',
            'status' => 'required|in:shipped,delivered',
        ]);

        return response()->json([
            'status' => $carrier->applyUpdate($event['event_id'], (int) $event['sub_order_id'], $event['status']),
        ]);
    }
}
