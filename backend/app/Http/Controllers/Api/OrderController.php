<?php

namespace App\Http\Controllers\Api;

use App\Contracts\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Services\CancellationService;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function preview(Request $request, PaymentGateway $gateway): JsonResponse
    {
        $data = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.variant_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:100',
        ]);
        $quantities = collect($data['items'])->pluck('quantity', 'variant_id');
        $variants = DB::table('variants')->join('products', 'variants.product_id', '=', 'products.id')
            ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('products.active', true)->where('seller_profiles.status', 'approved')
            ->whereIn('variants.id', $quantities->keys()->all())
            ->select('variants.id', 'variants.price_centimes', 'variants.stock_physical', 'variants.stock_reserved',
                'products.name', 'products.image', 'products.seller_id', 'seller_profiles.shop_name')->get();
        if ($variants->count() !== $quantities->count()) {
            throw ValidationException::withMessages(['items' => 'Un ou plusieurs articles ne sont plus disponibles.']);
        }
        $available = $gateway->isAvailable();
        $shippingPerSeller = (int) config('payments.shipping_per_seller_centimes', 3000);
        $groups = [];
        $subtotal = 0;
        foreach ($variants as $variant) {
            $quantity = (int) $quantities[$variant->id];
            if ($quantity > $variant->stock_physical - $variant->stock_reserved) {
                throw ValidationException::withMessages(['items' => 'Le stock a changé pour '.$variant->name.'.']);
            }
            $lineTotal = (int) $variant->price_centimes * $quantity;
            $subtotal += $lineTotal;
            $groups[$variant->seller_id] ??= [
                'seller_id' => $variant->seller_id,
                'seller_name' => $variant->shop_name,
                'shipping_centimes' => $available ? $shippingPerSeller : null,
                'items' => [],
            ];
            $groups[$variant->seller_id]['items'][] = [
                'variant_id' => $variant->id,
                'name' => $variant->name,
                'image' => $variant->image,
                'quantity' => $quantity,
                'unit_price_centimes' => (int) $variant->price_centimes,
                'total_centimes' => $lineTotal,
            ];
        }

        $shippingTotal = $available ? count($groups) * $shippingPerSeller : null;
        $total = $available ? $subtotal + $shippingTotal : null;

        return response()->json([
            'sellers' => array_values($groups),
            'subtotal_centimes' => $subtotal,
            'shipping_centimes' => $shippingTotal,
            'total_centimes' => $total,
            'currency' => config('payments.currency', 'MAD'),
            'checkout_available' => $available,
            'payment_driver' => $available ? $gateway->driver() : null,
            'payment_methods' => $available ? $gateway->supportedMethods() : [],
        ]);
    }

    public function create(Request $request, CheckoutService $checkout, PaymentGateway $gateway): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403, 'Accès réservé aux comptes acheteurs.');
        abort_if(app()->environment('production'), 503, 'Les commandes sont temporairement indisponibles : le paiement réel est en cours de configuration.');
        abort_unless(app()->environment('testing') || $gateway->isAvailable(), 503, 'Les commandes sont temporairement indisponibles : le paiement réel est en cours de configuration.');

        $data = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.variant_id' => 'required|integer|min:1',
            'items.*.quantity' => 'required|integer|min:1|max:100',
            'address_id' => 'nullable|integer|min:1',
            'payment_method' => 'nullable|in:sandbox_card,cod',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        $idempotencyKey = $data['idempotency_key'] ?? $request->header('Idempotency-Key');
        $idempotencyKey = is_string($idempotencyKey) && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null;

        $existing = $idempotencyKey
            ? DB::table('orders')->where('buyer_id', $request->user()->id)->where('idempotency_key', $idempotencyKey)->first()
            : null;

        $paymentMethod = $gateway->isAvailable() ? ($data['payment_method'] ?? 'sandbox_card') : null;

        $id = $checkout->create($request->user()->id, $data['items'], [
            'address_id' => $data['address_id'] ?? null,
            'payment_method' => $paymentMethod,
            'payment_driver' => $gateway->isAvailable() ? $gateway->driver() : null,
            'idempotency_key' => $idempotencyKey,
        ]);

        $order = DB::table('orders')->where('id', $id)->first();
        $payment = null;
        if ($gateway->isAvailable() && $order) {
            $payment = $gateway->initiate($order, $paymentMethod ?? 'sandbox_card', $idempotencyKey);
        }

        return response()->json([
            'id' => $id,
            'total_centimes' => (int) $order->total_centimes,
            'payment' => $payment,
            'idempotent_replay' => $existing !== null,
        ], $existing ? 200 : 201);
    }

    public function cancel(Request $request, int $id, CancellationService $cancellation): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403, 'Accès réservé aux comptes acheteurs.');
        $cancellation->cancel($id, (int) $request->user()->id);

        return response()->json(['status' => 'cancelled']);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403, 'Accès réservé aux comptes acheteurs.');
        $orders = DB::table('orders')->where('buyer_id', $request->user()->id)->orderByDesc('id')->get();
        if ($orders->isEmpty()) {
            return response()->json($orders);
        }
        $subOrders = DB::table('sub_orders')->leftJoin('seller_profiles', 'sub_orders.seller_id', '=', 'seller_profiles.user_id')
            ->whereIn('sub_orders.order_id', $orders->pluck('id'))->select('sub_orders.*', 'seller_profiles.shop_name as seller_name')->get();
        $lines = DB::table('order_lines')->join('variants', 'order_lines.variant_id', '=', 'variants.id')
            ->join('products', 'variants.product_id', '=', 'products.id')->whereIn('order_lines.sub_order_id', $subOrders->pluck('id'))
            ->select('order_lines.*', 'products.image')->get();
        $returns = DB::table('returns')->whereIn('order_line_id', $lines->pluck('id'))->get()->groupBy('order_line_id');
        $disputes = DB::table('disputes')->whereIn('sub_order_id', $subOrders->pluck('id'))->get()->groupBy('sub_order_id');
        foreach ($lines as $line) {
            $line->returns = $returns->get($line->id, collect())->values();
        }
        $linesBySubOrder = $lines->groupBy('sub_order_id');
        foreach ($subOrders as $sub) {
            $sub->lines = $linesBySubOrder->get($sub->id, collect())->values();
            $sub->disputes = $disputes->get($sub->id, collect())->values();
        }
        $subOrdersByOrder = $subOrders->groupBy('order_id');
        foreach ($orders as $order) {
            if ($order->shipping_address_encrypted) {
                try {
                    $order->shipping_address = json_decode(Crypt::decryptString($order->shipping_address_encrypted), true, 512, JSON_THROW_ON_ERROR);
                } catch (\Throwable) {
                    $order->shipping_address = null;
                }
            } else {
                $order->shipping_address = null;
            }
            unset($order->shipping_address_encrypted);
            $order->sub_orders = $subOrdersByOrder->get($order->id, collect())->values();
            $statuses = $order->sub_orders->pluck('status')->unique();
            $order->status = match (true) {
                $statuses->count() === 1 => $statuses->first(),
                $statuses->contains('cancelled') => 'partially_cancelled',
                $statuses->every(fn ($status) => in_array($status, ['delivered', 'completed'], true)) => 'partially_completed',
                $statuses->every(fn ($status) => in_array($status, ['shipped', 'delivered', 'completed'], true)) => 'partially_delivered',
                $statuses->contains(fn ($status) => in_array($status, ['shipped', 'delivered', 'completed'], true)) => 'partially_shipped',
                default => 'processing',
            };
        }

        return response()->json($orders);
    }
}
