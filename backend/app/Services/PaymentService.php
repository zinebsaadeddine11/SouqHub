<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(private LedgerService $ledger) {}

    /** @param array{event_id:string,order_id:int,amount_centimes:int} $event */
    public function capture(array $event): string
    {
        return DB::transaction(function () use ($event): string {
            $inserted = DB::table('webhook_events')->insertOrIgnore([
                'event_id' => $event['event_id'],
                'source' => 'payment',
                'payload' => json_encode($event, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return 'duplicate';
            }
            $order = DB::table('orders')->where('id', $event['order_id'])->lockForUpdate()->first();
            if (! $order || (int) $order->total_centimes !== $event['amount_centimes']) {
                throw ValidationException::withMessages(['order_id' => 'Unknown order or incorrect payment amount.']);
            }
            $subOrders = DB::table('sub_orders')->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            $subOrders = $subOrders->reject(fn ($sub) => $sub->status === 'cancelled');
            if ($subOrders->isEmpty() || $subOrders->contains(fn ($sub) => $sub->status !== 'pending_payment')) {
                return 'already_processed';
            }
            $reservations = DB::table('reservations')->where('order_id', $order->id)->whereIn('status', ['active', 'expired'])->orderBy('variant_id')->lockForUpdate()->get();
            if ($reservations->isEmpty()) {
                throw ValidationException::withMessages(['order_id' => 'Order has no reservation.']);
            }
            $expired = $reservations->contains(fn ($reservation) => $reservation->status !== 'active' || $reservation->expires_at <= now()->toDateTimeString());
            if ($expired) {
                foreach ($reservations as $reservation) {
                    if ($reservation->status === 'active') {
                        DB::table('variants')->where('id', $reservation->variant_id)->decrement('stock_reserved', $reservation->quantity);
                        DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'expired', 'updated_at' => now()]);
                    }
                }
                $available = true;
                foreach ($reservations as $reservation) {
                    $variant = DB::table('variants')->where('id', $reservation->variant_id)->lockForUpdate()->first();
                    if (! $variant || $variant->stock_physical - $variant->stock_reserved < $reservation->quantity) {
                        $available = false;
                    }
                }
                if (! $available) {
                    $amount = (int) $order->total_centimes;
                    $this->ledger->post('late-payment-'.$order->id, 'Payment captured after reservation expiry', [
                        ['account' => 'provider', 'side' => 'debit', 'amount_centimes' => $amount, 'sub_order_id' => null],
                        ['account' => 'refund_payable', 'side' => 'credit', 'amount_centimes' => $amount, 'sub_order_id' => null],
                    ]);
                    $this->ledger->post('late-refund-'.$order->id, 'Automatic simulated refund', [
                        ['account' => 'refund_payable', 'side' => 'debit', 'amount_centimes' => $amount, 'sub_order_id' => null],
                        ['account' => 'provider', 'side' => 'credit', 'amount_centimes' => $amount, 'sub_order_id' => null],
                    ]);
                    DB::table('sub_orders')->where('order_id', $order->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                    DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'refunded', 'updated_at' => now()]);

                    return 'refunded';
                }
                foreach ($reservations as $reservation) {
                    DB::table('variants')->where('id', $reservation->variant_id)->increment('stock_reserved', $reservation->quantity);
                    DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'active', 'updated_at' => now()]);
                }
            }
            foreach ($reservations as $reservation) {
                $affected = DB::update('UPDATE variants SET stock_reserved = stock_reserved - ?, stock_physical = stock_physical - ? WHERE id = ? AND stock_reserved >= ? AND stock_physical >= ?', [$reservation->quantity, $reservation->quantity, $reservation->variant_id, $reservation->quantity, $reservation->quantity]);
                if ($affected !== 1) {
                    throw ValidationException::withMessages(['items' => 'Reserved stock is inconsistent.']);
                }
                DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'consumed', 'updated_at' => now()]);
            }
            $entries = [['account' => 'provider', 'side' => 'debit', 'amount_centimes' => (int) $order->total_centimes, 'sub_order_id' => null]];
            foreach ($subOrders as $sub) {
                array_push($entries, ...$this->subOrderEscrowCredits($sub));
            }
            $this->ledger->post('payment-'.$order->id, 'Payment captured into escrow', $entries);
            DB::table('sub_orders')->where('order_id', $order->id)->where('status', 'pending_payment')->update(['status' => 'confirmed', 'updated_at' => now()]);
            DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'captured', 'updated_at' => now()]);

            return 'captured';
        }, 3);
    }

    public function captureCodForSubOrder(int $subOrderId): void
    {
        $reference = 'cod-payment-'.$subOrderId;
        if (DB::table('ledger_transactions')->where('reference', $reference)->exists()) {
            return;
        }
        $sub = DB::table('sub_orders')->where('id', $subOrderId)->lockForUpdate()->first();
        if (! $sub || $sub->payment_method !== 'cod' || $sub->status === 'cancelled') {
            return;
        }
        $credits = $this->subOrderEscrowCredits($sub);
        $total = array_sum(array_column($credits, 'amount_centimes'));
        if ($total <= 0) {
            return;
        }
        $entries = array_merge(
            [['account' => 'provider', 'side' => 'debit', 'amount_centimes' => $total, 'sub_order_id' => $sub->id]],
            $credits
        );
        $this->ledger->post($reference, 'Cash on delivery confirmed by carrier', $entries);

        $pendingCod = DB::table('sub_orders')
            ->where('order_id', $sub->order_id)
            ->where('payment_method', 'cod')
            ->where('status', '!=', 'cancelled')
            ->whereNull('delivered_at')
            ->exists();
        if (! $pendingCod) {
            DB::table('orders')->where('id', $sub->order_id)->update(['payment_status' => 'captured', 'updated_at' => now()]);
        }
    }

    /** @return list<array{account:string,side:string,amount_centimes:int,sub_order_id:int}> */
    private function subOrderEscrowCredits(object $sub): array
    {
        $lines = DB::table('order_lines')->where('sub_order_id', $sub->id)->get();
        $goods = 0;
        $commission = 0;
        $vat = 0;
        foreach ($lines as $line) {
            $lineTotal = $line->unit_price_centimes * $line->quantity;
            $goods += $lineTotal;
            $commission += intdiv($line->unit_price_centimes * $line->commission_basis_points, 10000) * $line->quantity;
            $vat += intdiv($line->unit_price_centimes, 6) * $line->quantity;
        }
        $seller = $goods - $vat - $commission;
        $entries = [];
        foreach (['escrow_seller' => $seller, 'escrow_commission' => $commission, 'escrow_vat' => $vat, 'escrow_shipping' => (int) $sub->shipping_centimes] as $account => $amount) {
            if ($amount > 0) {
                $entries[] = ['account' => $account, 'side' => 'credit', 'amount_centimes' => $amount, 'sub_order_id' => (int) $sub->id];
            }
        }

        return $entries;
    }
}
