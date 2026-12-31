<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendSimulatorWebhook;
use App\Services\CarrierService;
use App\Support\SellerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SimulatorController extends Controller
{
    public function payment(Request $request, int $orderId): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        abort_if(app()->environment('production'), 404);
        abort_unless(config('services.souqhub.payment_secret'), 503, 'Simulator is not configured.');
        DB::transaction(function () use ($request, $orderId): void {
            $order = DB::table('orders')->where('id', $orderId)->where('buyer_id', $request->user()->id)->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_unless($order->total_centimes > 0 && DB::table('sub_orders')->where('order_id', $orderId)->where('status', 'pending_payment')->exists(), 422, 'Order is not awaiting payment.');
            DB::table('orders')->where('id', $orderId)->update(['payment_started_at' => $order->payment_started_at ?? now(), 'updated_at' => now()]);
            SendSimulatorWebhook::dispatch('payment', ['event_id' => 'payment-'.$orderId, 'order_id' => $orderId, 'amount_centimes' => (int) $order->total_centimes]);
        }, 3);

        return response()->json(['message' => 'Simulated payment queued.'], 202);
    }

    public function carrier(Request $request, int $subOrderId): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageOrders($request->user()), 403);
        abort_if(app()->environment('production'), 404);
        $data = $request->validate(['status' => 'required|in:shipped,delivered']);
        $sub = DB::table('sub_orders')->where('id', $subOrderId)->where('seller_id', $shopId)->first();
        abort_unless($sub, 404);
        abort_unless(config('services.souqhub.carrier_secret'), 503, 'Simulator is not configured.');
        SendSimulatorWebhook::dispatch('carrier', ['event_id' => 'carrier-'.$subOrderId.'-'.$data['status'], 'sub_order_id' => $subOrderId, 'status' => $data['status']]);

        return response()->json(['message' => 'Carrier update queued.'], 202);
    }

    public function sandboxCarrier(Request $request, int $subOrderId, CarrierService $carrier): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageOrders($request->user()), 403);
        abort_if(app()->environment('production') || config('payments.driver') !== 'sandbox', 404);
        $data = $request->validate(['status' => 'required|in:shipped,delivered']);
        $sub = DB::table('sub_orders')->where('id', $subOrderId)->where('seller_id', $shopId)->first();
        abort_unless($sub, 404);

        $result = $carrier->applyUpdate('sandbox-carrier-'.$subOrderId.'-'.$data['status'], $subOrderId, $data['status']);

        return response()->json(['status' => $result, 'sub_order_status' => $data['status']]);
    }
}
