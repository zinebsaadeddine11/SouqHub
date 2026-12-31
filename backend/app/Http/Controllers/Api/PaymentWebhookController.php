<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentService $payments): JsonResponse
    {
        $event = $request->validate(['event_id' => 'required|string|max:190', 'order_id' => 'required|integer|min:1', 'amount_centimes' => 'required|integer|min:1']);

        return response()->json(['status' => $payments->capture(['event_id' => $event['event_id'], 'order_id' => (int) $event['order_id'], 'amount_centimes' => (int) $event['amount_centimes']])]);
    }
}
