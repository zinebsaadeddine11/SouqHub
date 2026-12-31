<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EscrowService
{
    public function __construct(private LedgerService $ledger) {}

    public function release(int $subOrderId, bool $simulate = false): bool
    {
        if (app()->environment('production')) {
            return false;
        }

        return DB::transaction(function () use ($subOrderId, $simulate): bool {
            $sub = DB::table('sub_orders')->where('id', $subOrderId)->lockForUpdate()->first();
            if (! $sub || $sub->released_at || $sub->status !== 'delivered' || ! $sub->delivered_at) {
                return false;
            }
            if (! $simulate && now()->lt(Carbon::parse($sub->delivered_at)->addDays(7))) {
                return false;
            }
            if (DB::table('disputes')->where('sub_order_id', $subOrderId)->where('status', 'open')->exists() || DB::table('returns')->join('order_lines', 'returns.order_line_id', '=', 'order_lines.id')->where('order_lines.sub_order_id', $subOrderId)->whereIn('returns.status', ['requested', 'accepted'])->exists()) {
                return false;
            }
            $amounts = [];
            foreach (['escrow_seller', 'escrow_commission', 'escrow_vat', 'escrow_shipping'] as $account) {
                $credits = (int) DB::table('ledger_entries')->where('sub_order_id', $subOrderId)->where('account', $account)->where('side', 'credit')->sum('amount_centimes');
                $debits = (int) DB::table('ledger_entries')->where('sub_order_id', $subOrderId)->where('account', $account)->where('side', 'debit')->sum('amount_centimes');
                $amounts[$account] = $credits - $debits;
                if ($amounts[$account] < 0) {
                    throw ValidationException::withMessages(['ledger' => 'Negative escrow balance.']);
                }
            }
            $entries = [];
            foreach ($amounts as $account => $amount) {
                if ($amount > 0) {
                    $entries[] = ['account' => $account, 'side' => 'debit', 'amount_centimes' => $amount, 'sub_order_id' => $subOrderId];
                }
            }
            $seller = $amounts['escrow_seller'] + $amounts['escrow_vat'] + $amounts['escrow_shipping'];
            if ($seller > 0) {
                $entries[] = ['account' => 'seller_balance', 'side' => 'credit', 'amount_centimes' => $seller, 'sub_order_id' => $subOrderId];
            }
            if ($amounts['escrow_commission'] > 0) {
                $entries[] = ['account' => 'commission_income', 'side' => 'credit', 'amount_centimes' => $amounts['escrow_commission'], 'sub_order_id' => $subOrderId];
            }
            if ($entries !== []) {
                $this->ledger->post('release-'.$subOrderId, 'Escrow released', $entries);
            }
            DB::table('sub_orders')->where('id', $subOrderId)->update(['status' => 'completed', 'released_at' => now(), 'updated_at' => now()]);

            return true;
        }, 3);
    }
}
