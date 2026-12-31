<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockReservationService
{
    /** @param array<int,int> $quantities */
    public function reserve(int $orderId, array $quantities): void
    {
        DB::transaction(function () use ($orderId, $quantities): void {
            ksort($quantities, SORT_NUMERIC);
            foreach ($quantities as $variantId => $quantity) {
                if ($quantity < 1 || DB::update('UPDATE variants SET stock_reserved = stock_reserved + ? WHERE id = ? AND (stock_physical - stock_reserved) >= ?', [$quantity, $variantId, $quantity]) !== 1) {
                    throw ValidationException::withMessages(['items' => "Variant {$variantId} is out of stock."]);
                }
                DB::table('reservations')->insert(['order_id' => $orderId, 'variant_id' => $variantId, 'quantity' => $quantity, 'status' => 'active', 'expires_at' => now()->addMinutes(15), 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    public function releaseExpired(): int
    {
        $ids = DB::table('reservations')->where('status', 'active')->where('expires_at', '<=', now())->orderBy('id')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id): int {
                $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
                if (! $reservation || $reservation->status !== 'active' || $reservation->expires_at > now()->toDateTimeString()) {
                    return 0;
                }
                DB::table('variants')->where('id', $reservation->variant_id)->decrement('stock_reserved', $reservation->quantity);
                DB::table('reservations')->where('id', $id)->update(['status' => 'expired', 'updated_at' => now()]);

                return 1;
            });
        }

        return $count;
    }
}
