<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(private StockReservationService $stock) {}

    /**
     * @param list<array{variant_id:int,quantity:int}> $items
     * @param array{address_id?:?int,payment_method?:?string,idempotency_key?:?string,payment_driver?:?string} $options
     */
    public function create(int $buyerId, array $items, array $options = []): int
    {
        $idempotencyKey = isset($options['idempotency_key']) && trim((string) $options['idempotency_key']) !== ''
            ? trim((string) $options['idempotency_key'])
            : null;

        if ($idempotencyKey !== null) {
            $existing = DB::table('orders')
                ->where('buyer_id', $buyerId)
                ->where('idempotency_key', $idempotencyKey)
                ->value('id');
            if ($existing) {
                return (int) $existing;
            }
        }

        $quantities = [];
        foreach ($items as $item) {
            $quantities[$item['variant_id']] = ($quantities[$item['variant_id']] ?? 0) + $item['quantity'];
        }
        ksort($quantities, SORT_NUMERIC);

        $addressId = $options['address_id'] ?? null;
        $encryptedAddress = null;
        if ($addressId !== null) {
            $address = DB::table('addresses')->where('id', $addressId)->where('user_id', $buyerId)->first();
            if (! $address) {
                throw ValidationException::withMessages(['address_id' => 'Adresse de livraison introuvable.']);
            }
            $encryptedAddress = Crypt::encryptString(json_encode([
                'full_name' => $address->full_name,
                'phone' => $address->phone,
                'address_line' => $address->address_line,
                'city' => $address->city,
                'postal_code' => $address->postal_code,
            ], JSON_THROW_ON_ERROR));
        }

        $paymentMethod = $options['payment_method'] ?? null;
        $paymentDriver = $options['payment_driver'] ?? null;
        $shippingPerSeller = (int) config('payments.shipping_per_seller_centimes', 3000);

        try {
            return DB::transaction(function () use ($buyerId, $quantities, $encryptedAddress, $idempotencyKey, $paymentMethod, $paymentDriver, $shippingPerSeller): int {
                if ($idempotencyKey !== null) {
                    $existing = DB::table('orders')->where('buyer_id', $buyerId)->where('idempotency_key', $idempotencyKey)->lockForUpdate()->value('id');
                    if ($existing) {
                        return (int) $existing;
                    }
                }

                $variants = DB::table('variants')
                    ->join('products', 'variants.product_id', '=', 'products.id')
                    ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
                    ->where('products.active', true)
                    ->where('seller_profiles.status', 'approved')
                    ->whereIn('variants.id', array_keys($quantities))
                    ->select('variants.*', 'products.name as product_name', 'products.seller_id')
                    ->orderBy('variants.id')
                    ->get()
                    ->keyBy('id');

                if ($variants->count() !== count($quantities)) {
                    throw ValidationException::withMessages(['items' => 'One or more items are unavailable.']);
                }

                $total = 0;
                $sellers = [];
                foreach ($quantities as $id => $quantity) {
                    $variant = $variants[$id];
                    $total += $variant->price_centimes * $quantity;
                    $sellers[$variant->seller_id] = true;
                }
                $total += count($sellers) * $shippingPerSeller;

                $orderId = DB::table('orders')->insertGetId([
                    'buyer_id' => $buyerId,
                    'total_centimes' => $total,
                    'shipping_address_encrypted' => $encryptedAddress,
                    'payment_driver' => $paymentDriver,
                    'payment_method' => $paymentMethod,
                    'payment_status' => $paymentMethod === 'cod' ? 'cod_pending_delivery' : 'pending',
                    'idempotency_key' => $idempotencyKey,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->stock->reserve($orderId, $quantities);

                $subStatus = $paymentMethod === 'cod' ? 'confirmed' : 'pending_payment';
                if ($paymentMethod === 'cod') {
                    foreach ($quantities as $variantId => $qty) {
                        $affected = DB::update('UPDATE variants SET stock_reserved = stock_reserved - ?, stock_physical = stock_physical - ? WHERE id = ? AND stock_reserved >= ? AND stock_physical >= ?', [$qty, $qty, $variantId, $qty, $qty]);
                        if ($affected !== 1) {
                            throw ValidationException::withMessages(['items' => 'Stock commitment failed.']);
                        }
                    }
                    DB::table('reservations')->where('order_id', $orderId)->update(['status' => 'consumed', 'updated_at' => now()]);
                }

                $subOrders = [];
                foreach (array_keys($sellers) as $seller) {
                    $subOrders[$seller] = DB::table('sub_orders')->insertGetId([
                        'order_id' => $orderId,
                        'seller_id' => $seller,
                        'status' => $subStatus,
                        'payment_method' => $paymentMethod,
                        'shipping_centimes' => $shippingPerSeller,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                foreach ($quantities as $id => $quantity) {
                    $variant = $variants[$id];
                    DB::table('order_lines')->insert([
                        'sub_order_id' => $subOrders[$variant->seller_id],
                        'variant_id' => $id,
                        'product_name' => $variant->product_name,
                        'quantity' => $quantity,
                        'unit_price_centimes' => $variant->price_centimes,
                        'commission_basis_points' => 1000,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return $orderId;
            }, 3);
        } catch (QueryException $exception) {
            if ($idempotencyKey !== null) {
                $existing = DB::table('orders')->where('buyer_id', $buyerId)->where('idempotency_key', $idempotencyKey)->value('id');
                if ($existing) {
                    return (int) $existing;
                }
            }
            throw $exception;
        }
    }
}
