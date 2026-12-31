<?php

namespace App\Http\Controllers\Api;

use App\Contracts\PaymentGateway;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SandboxPaymentController extends Controller
{
    public function confirm(Request $request, int $orderId, PaymentGateway $gateway): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403, 'Accès réservé aux comptes acheteurs.');
        abort_if(app()->environment('production') || ! $gateway->isAvailable(), 503, 'Le paiement Sandbox est désactivé.');

        $data = $request->validate([
            'outcome' => 'required|in:authorized,failed',
        ]);

        $order = DB::table('orders')->where('id', $orderId)->where('buyer_id', $request->user()->id)->first();
        abort_unless($order, 404);

        return response()->json($gateway->confirm($order, $data));
    }
}
