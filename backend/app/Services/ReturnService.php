<?php

namespace App\Services;

use App\Contracts\PaymentGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnService
{
    public function __construct(
        private LedgerService $ledger,
        private PaymentGateway $gateway,
    ) {}

    public function refund(int $returnId): void
    {
        abort_if(app()->environment('production'), 503, 'Le remboursement réel est en cours de configuration.');
        abort_unless(app()->environment('testing') || $this->gateway->isAvailable(), 503, 'Le remboursement réel est en cours de configuration.');

        DB::transaction(function () use ($returnId): void {
            $request = DB::table('returns')->where('id', $returnId)->first();
            if (! $request) {
                throw ValidationException::withMessages(['return' => 'Return not found.']);
            }
            $line = DB::table('order_lines')->where('id', $request->order_line_id)->first();
            $sub = DB::table('sub_orders')->where('id', $line->sub_order_id)->lockForUpdate()->first();
            $order = DB::table('orders')->where('id', $sub->order_id)->first();
            $request = DB::table('returns')->where('id', $returnId)->lockForUpdate()->first();
            $line = DB::table('order_lines')->where('id', $request->order_line_id)->lockForUpdate()->first();
            if ($request->status !== 'accepted' || $sub->released_at || $line->refunded_quantity + $request->quantity > $line->quantity) {
                throw ValidationException::withMessages(['return' => 'Return cannot be refunded.']);
            }
            $vat = intdiv($line->unit_price_centimes, 6);
            $commission = intdiv($line->unit_price_centimes * $line->commission_basis_points, 10000);
            $seller = $line->unit_price_centimes - $vat - $commission;
            $after = $line->refunded_quantity + $request->quantity;
            $entries = [];
            foreach (['escrow_seller' => $seller, 'escrow_commission' => $commission, 'escrow_vat' => $vat] as $account => $perUnit) {
                $amount = $perUnit * $request->quantity;
                if ($amount > 0) {
                    $entries[] = ['account' => $account, 'side' => 'debit', 'amount_centimes' => $amount, 'sub_order_id' => $sub->id];
                }
            }
            $refund = $line->unit_price_centimes * $request->quantity;
            $entries[] = ['account' => 'provider', 'side' => 'credit', 'amount_centimes' => $refund, 'sub_order_id' => $sub->id];

            if ($this->gateway->isAvailable()) {
                $this->gateway->refund((string) ($order->payment_reference ?: 'order-'.$order->id), $refund, (string) $request->reason);
            }

            $this->ledger->post('return-'.$returnId, 'Refund on return #'.$returnId, $entries);
            DB::table('order_lines')->where('id', $line->id)->update(['refunded_quantity' => $after, 'updated_at' => now()]);
            DB::table('returns')->where('id', $returnId)->update(['status' => 'refunded', 'updated_at' => now()]);
        }, 3);
    }
}
