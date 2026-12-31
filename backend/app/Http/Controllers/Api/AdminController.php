<?php

namespace App\Http\Controllers\Api;

use App\Contracts\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Services\EscrowService;
use App\Services\ReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    private function authorizeModerator(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['moderator', 'admin'], true), 403);
    }

    public function dashboard(Request $request, PaymentGateway $gateway): JsonResponse
    {
        $role = $request->user()->role;
        abort_unless(in_array($role, ['moderator', 'admin', 'finance'], true), 403);
        $isModerator = in_array($role, ['moderator', 'admin'], true);
        $isFinance = in_array($role, ['finance', 'admin'], true);

        $sellers = [];
        if ($isModerator) {
            $profiles = DB::table('seller_profiles')->orderByDesc('id')->get();
            foreach ($profiles as $profile) {
                $sellers[] = SellerController::serializeApplication($profile);
            }
        }

        $escrowSummary = null;
        if ($isFinance) {
            $escrowSummary = [
                'pending_release_count' => DB::table('sub_orders')->where('status', 'delivered')->whereNull('released_at')->count(),
                'releasable_now_count' => DB::table('sub_orders')->where('status', 'delivered')->whereNull('released_at')->where('delivered_at', '<=', now()->subDays(7))->count(),
                'released_count' => DB::table('sub_orders')->whereNotNull('released_at')->count(),
            ];
        }

        return response()->json([
            'sellers' => $sellers,
            'disputes' => $isModerator ? DB::table('disputes')->orderByDesc('id')->get() : [],
            'ledger_debits' => $isFinance ? (int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes') : null,
            'ledger_credits' => $isFinance ? (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes') : null,
            'escrow_summary' => $escrowSummary,
            'sandbox_enabled' => $isFinance ? $gateway->isAvailable() : false,
        ]);
    }

    public function decideSeller(Request $request, int $id): JsonResponse
    {
        $this->authorizeModerator($request);
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected,changes_requested',
            'reason' => 'nullable|string|max:1000',
        ]);
        if ($data['decision'] !== 'approved' && trim((string) ($data['reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => 'Un motif est obligatoire pour refuser ou demander un complément.']);
        }

        DB::transaction(function () use ($request, $id, $data): void {
            $profile = DB::table('seller_profiles')->where('id', $id)->lockForUpdate()->first();
            abort_unless($profile, 404);
            if (! in_array($profile->status, ['pending', 'changes_requested'], true)) {
                throw ValidationException::withMessages(['decision' => 'Seller application already decided.']);
            }
            $fromStatus = $profile->status;
            $update = [
                'status' => $data['decision'],
                'decision_reason' => $data['reason'] ?? null,
                'updated_at' => now(),
            ];
            if ($data['decision'] === 'approved' && empty($profile->return_address) && ! empty($profile->business_address)) {
                $update['return_address'] = trim($profile->shop_name."\n".$profile->business_address.($profile->city ? "\n".$profile->city : ''));
            }
            DB::table('seller_profiles')->where('id', $id)->update($update);

            DB::table('seller_application_events')->insert([
                'seller_profile_id' => $id,
                'actor_id' => $request->user()->id,
                'action' => $data['decision'],
                'from_status' => $fromStatus,
                'to_status' => $data['decision'],
                'comment' => $data['reason'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($data['decision'] === 'approved') {
                DB::table('users')
                    ->where('id', $profile->user_id)
                    ->where('role', 'buyer')
                    ->update(['role' => 'seller', 'updated_at' => now()]);
            }
        });

        return response()->json(['status' => $data['decision']]);
    }

    public function resolveDispute(Request $request, int $id, ReturnService $returns): JsonResponse
    {
        $this->authorizeModerator($request);
        $data = $request->validate(['decision' => 'required|in:refund_buyer,release_seller']);
        DB::transaction(function () use ($id, $data, $returns): void {
            $dispute = DB::table('disputes')->where('id', $id)->first();
            abort_unless($dispute, 404);
            $sub = DB::table('sub_orders')->where('id', $dispute->sub_order_id)->lockForUpdate()->first();
            $dispute = DB::table('disputes')->where('id', $id)->lockForUpdate()->first();
            if ($dispute->status !== 'open' || $sub->released_at) {
                throw ValidationException::withMessages(['decision' => 'Dispute cannot be resolved.']);
            }
            if ($data['decision'] === 'refund_buyer') {
                $lines = DB::table('order_lines')->where('sub_order_id', $sub->id)->orderBy('id')->get();
                foreach ($lines as $line) {
                    $quantity = $line->quantity - $line->refunded_quantity;
                    if ($quantity > 0) {
                        DB::table('returns')->where('order_line_id', $line->id)->whereIn('status', ['requested', 'accepted'])->update(['status' => 'cancelled', 'updated_at' => now()]);
                        $returnId = DB::table('returns')->insertGetId(['order_line_id' => $line->id, 'quantity' => $quantity, 'reason' => 'Dispute decision', 'status' => 'accepted', 'created_at' => now(), 'updated_at' => now()]);
                        $returns->refund($returnId);
                    }
                }
            }
            DB::table('disputes')->where('id', $id)->update(['status' => 'resolved', 'decision' => $data['decision'], 'updated_at' => now()]);
        }, 3);

        return response()->json(['status' => 'resolved', 'decision' => $data['decision']]);
    }

    public function releaseEscrow(Request $request, EscrowService $escrow): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'finance'], true), 403);
        $summary = $this->runEscrowRelease($escrow, false);

        return response()->json($summary);
    }

    public function sandboxReleaseEscrow(Request $request, EscrowService $escrow, PaymentGateway $gateway): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'finance'], true), 403);
        abort_if(app()->environment('production') || ! $gateway->isAvailable(), 404);
        $summary = $this->runEscrowRelease($escrow, true);

        return response()->json($summary);
    }

    /** @return array{released_count:int,pending_delivered_count:int,waiting_7d_count:int,blocked_count:int} */
    private function runEscrowRelease(EscrowService $escrow, bool $simulate): array
    {
        $deliveredIds = DB::table('sub_orders')
            ->where('status', 'delivered')
            ->whereNull('released_at')
            ->pluck('id');

        $released = 0;
        $blocked = 0;
        $waiting7d = 0;

        foreach ($deliveredIds as $subId) {
            $subId = (int) $subId;
            if ($escrow->release($subId, $simulate)) {
                $released++;
                continue;
            }
            $hasOpenIssue = DB::table('disputes')->where('sub_order_id', $subId)->where('status', 'open')->exists()
                || DB::table('returns')->join('order_lines', 'returns.order_line_id', '=', 'order_lines.id')
                    ->where('order_lines.sub_order_id', $subId)
                    ->whereIn('returns.status', ['requested', 'accepted'])
                    ->exists();
            if ($hasOpenIssue) {
                $blocked++;
            } else {
                $waiting7d++;
            }
        }

        return [
            'released_count' => $released,
            'pending_delivered_count' => $deliveredIds->count(),
            'waiting_7d_count' => $waiting7d,
            'blocked_count' => $blocked,
        ];
    }

    public function exportLedger(Request $request): StreamedResponse
    {
        abort_unless(in_array($request->user()->role, ['finance', 'admin'], true), 403);
        $filename = 'souqhub-grand-livre-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'transaction_id',
                'reference',
                'description',
                'entry_id',
                'sub_order_id',
                'account',
                'side',
                'amount_centimes',
                'amount_mad',
                'created_at',
            ]);

            $sanitize = static function (?string $value): string {
                $str = (string) $value;
                if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    return "'".$str;
                }

                return $str;
            };

            $rows = DB::table('ledger_entries')
                ->join('ledger_transactions', 'ledger_entries.ledger_transaction_id', '=', 'ledger_transactions.id')
                ->orderBy('ledger_entries.id')
                ->select(
                    'ledger_transactions.id as transaction_id',
                    'ledger_transactions.reference',
                    'ledger_transactions.description',
                    'ledger_entries.id as entry_id',
                    'ledger_entries.sub_order_id',
                    'ledger_entries.account',
                    'ledger_entries.side',
                    'ledger_entries.amount_centimes',
                    'ledger_entries.created_at'
                );

            foreach ($rows->cursor() as $row) {
                fputcsv($out, [
                    (int) $row->transaction_id,
                    $sanitize($row->reference),
                    $sanitize($row->description),
                    (int) $row->entry_id,
                    $row->sub_order_id !== null ? (int) $row->sub_order_id : '',
                    $sanitize($row->account),
                    $row->side,
                    (int) $row->amount_centimes,
                    number_format(((int) $row->amount_centimes) / 100, 2, '.', ''),
                    (string) $row->created_at,
                ]);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
