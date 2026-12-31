<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CancellationService
{
    public function __construct(private LedgerService $ledger) {}

    public function cancel(int $subOrderId, int $buyerId): void
    {
        DB::transaction(function () use ($subOrderId, $buyerId): void {
            $record = DB::table('sub_orders')->where('id', $subOrderId)->first();
            abort_unless($record, 404);
            $order = DB::table('orders')->where('id', $record->order_id)->lockForUpdate()->first();
            abort_unless((int) $order->buyer_id === $buyerId, 403);
            $sub = DB::table('sub_orders')->where('id', $subOrderId)->lockForUpdate()->first();
            if (! in_array($sub->status, ['pending_payment', 'confirmed', 'accepted', 'preparing'], true) || $sub->released_at || DB::table('disputes')->where('sub_order_id', $subOrderId)->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['order' => 'This seller order cannot be cancelled.']);
            }
            $lines = DB::table('order_lines')->where('sub_order_id', $subOrderId)->orderBy('variant_id')->lockForUpdate()->get();
            if ($lines->contains(fn ($line) => $line->refunded_quantity > 0)) {
                throw ValidationException::withMessages(['order' => 'A partially refunded order cannot be cancelled.']);
            }
            if ($sub->status === 'pending_payment') {
                if ($order->payment_started_at) {
                    throw ValidationException::withMessages(['order' => 'Payment is already in progress.']);
                }
                $variants = $lines->pluck('variant_id')->all();
                $reservations = DB::table('reservations')->where('order_id', $order->id)->whereIn('variant_id', $variants)->orderBy('variant_id')->lockForUpdate()->get();
                foreach ($reservations as $reservation) {
                    if ($reservation->status === 'active') {
                        DB::table('variants')->where('id', $reservation->variant_id)->decrement('stock_reserved', $reservation->quantity);
                    }
                    DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                }
                $amount = (int) $sub->shipping_centimes;
                foreach ($lines as $line) {
                    $amount += $line->unit_price_centimes * $line->quantity;
                }
                DB::table('orders')->where('id', $order->id)->decrement('total_centimes', $amount);
            } else {
                $entries = [];
                $refund = 0;
                foreach (['escrow_seller', 'escrow_commission', 'escrow_vat', 'escrow_shipping'] as $account) {
                    $credits = (int) DB::table('ledger_entries')->where('sub_order_id', $subOrderId)->where('account', $account)->where('side', 'credit')->sum('amount_centimes');
                    $debits = (int) DB::table('ledger_entries')->where('sub_order_id', $subOrderId)->where('account', $account)->where('side', 'debit')->sum('amount_centimes');
                    $amount = $credits - $debits;
                    if ($amount < 0) {
                        throw ValidationException::withMessages(['ledger' => 'Negative escrow balance.']);
                    }
                    if ($amount > 0) {
                        $entries[] = ['account' => $account, 'side' => 'debit', 'amount_centimes' => $amount, 'sub_order_id' => $subOrderId];
                        $refund += $amount;
                    }
                }
                if ($sub->payment_method !== 'cod' && $refund <= 0) {
                    throw ValidationException::withMessages(['ledger' => 'No escrow is available to refund.']);
                }
                if ($refund > 0) {
                    $entries[] = ['account' => 'provider', 'side' => 'credit', 'amount_centimes' => $refund, 'sub_order_id' => $subOrderId];
                    $this->ledger->post('cancel-'.$subOrderId, 'Cancellation refund', $entries);
                }
                foreach ($lines as $line) {
                    DB::table('variants')->where('id', $line->variant_id)->increment('stock_physical', $line->quantity);
                }
            }
            DB::table('sub_orders')->where('id', $subOrderId)->update(['status' => 'cancelled', 'updated_at' => now()]);
        }, 3);
    }
}
