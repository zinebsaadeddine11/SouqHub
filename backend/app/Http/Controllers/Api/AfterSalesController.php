<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReturnService;
use App\Support\SellerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AfterSalesController extends Controller
{
    public function requestReturn(Request $request, int $lineId): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate(['quantity' => 'required|integer|min:1', 'reason' => 'required|string|max:1000', 'sender_address' => 'nullable|string|max:1000']);
        $id = DB::transaction(function () use ($request, $lineId, $data): int {
            $line = DB::table('order_lines')->where('id', $lineId)->first();
            abort_unless($line, 404);
            $sub = DB::table('sub_orders')->where('id', $line->sub_order_id)->lockForUpdate()->first();
            $order = DB::table('orders')->where('id', $sub->order_id)->first();
            abort_unless((int) $order->buyer_id === (int) $request->user()->id, 403);
            $line = DB::table('order_lines')->where('id', $lineId)->lockForUpdate()->first();
            $pending = (int) DB::table('returns')->where('order_line_id', $lineId)->whereIn('status', ['requested', 'accepted'])->sum('quantity');
            if ($sub->status !== 'delivered' || $sub->released_at || $line->refunded_quantity + $pending + $data['quantity'] > $line->quantity) {
                throw ValidationException::withMessages(['quantity' => 'Return is unavailable for this quantity or order state.']);
            }

            return DB::table('returns')->insertGetId(['order_line_id' => $lineId, 'quantity' => $data['quantity'], 'reason' => $data['reason'], 'sender_address' => $data['sender_address'] ?? null, 'status' => 'requested', 'created_at' => now(), 'updated_at' => now()]);
        }, 3);

        return response()->json(['id' => $id, 'status' => 'requested'], 201);
    }

    public function acceptReturn(Request $request, int $id): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageOrders($request->user()), 403);
        abort_if(app()->environment('production'), 503, 'Les étiquettes de retour réelles sont en cours de configuration.');

        $return = DB::table('returns')->join('order_lines', 'returns.order_line_id', '=', 'order_lines.id')->join('sub_orders', 'order_lines.sub_order_id', '=', 'sub_orders.id')->where('returns.id', $id)->where('sub_orders.seller_id', $shopId)->select('returns.*')->first();
        abort_unless($return, 404);
        $changed = DB::table('returns')->where('id', $id)->where('status', 'requested')->update(['status' => 'accepted', 'tracking_code' => 'RET-'.strtoupper(Str::random(12)), 'updated_at' => now()]);
        if (! $changed) {
            throw ValidationException::withMessages(['status' => 'Return is not pending.']);
        }

        return response()->json(['status' => 'accepted']);
    }

    public function receiveReturn(Request $request, int $id, ReturnService $returns): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageOrders($request->user()), 403);
        $owned = DB::table('returns')->join('order_lines', 'returns.order_line_id', '=', 'order_lines.id')->join('sub_orders', 'order_lines.sub_order_id', '=', 'sub_orders.id')->where('returns.id', $id)->where('sub_orders.seller_id', $shopId)->exists();
        abort_unless($owned, 404);
        $returns->refund($id);

        return response()->json(['status' => 'refunded']);
    }

    public function label(Request $request, int $id): Response
    {
        abort_if(app()->environment('production'), 503, 'Les étiquettes de retour réelles sont en cours de configuration.');

        $return = DB::table('returns')->join('order_lines', 'returns.order_line_id', '=', 'order_lines.id')->join('sub_orders', 'order_lines.sub_order_id', '=', 'sub_orders.id')->join('orders', 'sub_orders.order_id', '=', 'orders.id')->join('seller_profiles', 'seller_profiles.user_id', '=', 'sub_orders.seller_id')->where('returns.id', $id)->select('returns.*', 'orders.buyer_id', 'sub_orders.seller_id', 'seller_profiles.shop_name', 'seller_profiles.return_address')->first();
        abort_unless($return, 404);
        $user = $request->user();
        $shopId = SellerAccess::canManageOrders($user) ? SellerAccess::shopOwnerId($user) : null;
        abort_unless((int) $return->buyer_id === (int) $user->id || ($shopId !== null && (int) $return->seller_id === $shopId) || in_array($user->role, ['admin', 'moderator'], true), 403);
        if (! in_array($return->status, ['accepted', 'refunded'], true) || ! $return->tracking_code || ! $return->sender_address || ! $return->return_address) {
            throw ValidationException::withMessages(['label' => 'A return address and sender address are required before the label is available.']);
        }
        $from = nl2br(e($return->sender_address));
        $to = nl2br(e($return->return_address));
        $shop = e($return->shop_name);
        $tracking = e($return->tracking_code);
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Return label</title><style>body{font:16px Arial;color:#111;margin:24px}.label{border:3px solid #111;padding:24px;max-width:600px}.banner{border-bottom:2px solid #111;padding-bottom:12px;font-weight:bold}.cols{display:flex;gap:30px;margin:25px 0}.cols>div{flex:1}.code{border-top:2px solid #111;padding-top:20px;font: bold 28px monospace;letter-spacing:2px}small{display:block;margin-top:18px}</style></head><body><div class="label"><div class="banner">SOUQHUB · SIMULATED RETURN SHIPPING</div><div class="cols"><div><b>FROM</b><p>'.$from.'</p></div><div><b>RETURN TO · '.$shop.'</b><p>'.$to.'</p></div></div><div class="code">'.$tracking.'</div><small>DEMO LABEL — NOT VALID WITH A REAL CARRIER. Print from your browser.</small></div></body></html>';

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Content-Disposition', 'attachment; filename="souqhub-return-'.$id.'.html"')->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'")->header('X-Content-Type-Options', 'nosniff');
    }

    public function openDispute(Request $request, int $subId): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate(['reason' => 'required|string|max:2000']);
        $id = DB::transaction(function () use ($request, $subId, $data): int {
            $sub = DB::table('sub_orders')->where('id', $subId)->lockForUpdate()->first();
            abort_unless($sub, 404);
            $order = DB::table('orders')->where('id', $sub->order_id)->first();
            abort_unless((int) $order->buyer_id === (int) $request->user()->id, 403);
            if ($sub->released_at || ! in_array($sub->status, ['confirmed', 'accepted', 'preparing', 'shipped', 'delivered'], true) || DB::table('disputes')->where('sub_order_id', $subId)->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['dispute' => 'Dispute cannot be opened.']);
            }

            return DB::table('disputes')->insertGetId(['sub_order_id' => $subId, 'buyer_id' => $request->user()->id, 'reason' => $data['reason'], 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        }, 3);

        return response()->json(['id' => $id, 'status' => 'open'], 201);
    }
}
