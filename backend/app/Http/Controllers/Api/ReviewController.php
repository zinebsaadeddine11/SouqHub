<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SellerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviewController extends Controller
{
    public function index(int $variantId): JsonResponse
    {
        $product = DB::table('variants')->join('products', 'variants.product_id', '=', 'products.id')
            ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('variants.id', $variantId)->where('products.active', true)->where('seller_profiles.status', 'approved')
            ->value('products.id');
        abort_unless($product, 404);
        $reviews = DB::table('reviews')->join('users', 'reviews.buyer_id', '=', 'users.id')
            ->where('reviews.product_id', $product)->where('reviews.hidden', false)->orderByDesc('reviews.created_at')
            ->select('reviews.id', 'reviews.rating', 'reviews.body', 'reviews.seller_reply', 'reviews.created_at', 'users.name as author')->paginate(20);

        $seller = DB::table('products')->where('id', $product)->value('seller_id');
        $productStats = DB::table('reviews')->where('product_id', $product)->where('hidden', false)->selectRaw('COUNT(*) as total, AVG(rating) as average')->first();
        $sellerStats = DB::table('reviews')->where('seller_id', $seller)->where('hidden', false)->selectRaw('COUNT(*) as total, AVG(rating) as average')->first();

        return response()->json($reviews->toArray() + ['product_rating' => $productStats, 'seller_rating' => $sellerStats]);
    }

    public function store(Request $request, int $lineId): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate(['rating' => 'required|integer|min:1|max:5', 'body' => 'required|string|min:3|max:2000']);
        $id = DB::transaction(function () use ($request, $lineId, $data): int {
            $line = DB::table('order_lines')->join('sub_orders', 'order_lines.sub_order_id', '=', 'sub_orders.id')
                ->join('orders', 'sub_orders.order_id', '=', 'orders.id')
                ->join('variants', 'order_lines.variant_id', '=', 'variants.id')
                ->where('order_lines.id', $lineId)->where('orders.buyer_id', $request->user()->id)
                ->select('orders.id as order_id', 'variants.product_id', 'sub_orders.seller_id', 'sub_orders.status')->first();
            abort_unless($line, 404);
            DB::table('orders')->where('id', $line->order_id)->lockForUpdate()->first();
            if (! in_array($line->status, ['delivered', 'completed'], true)) {
                throw ValidationException::withMessages(['rating' => 'Un avis est possible après la livraison.']);
            }
            if (DB::table('reviews')->where('order_id', $line->order_id)->where('product_id', $line->product_id)->exists()) {
                throw ValidationException::withMessages(['rating' => 'Un avis a déjà été publié pour ce produit et cette commande.']);
            }

            return DB::table('reviews')->insertGetId(['order_id' => $line->order_id, 'product_id' => $line->product_id,
                'buyer_id' => $request->user()->id, 'seller_id' => $line->seller_id, 'rating' => $data['rating'],
                'body' => $data['body'], 'created_at' => now(), 'updated_at' => now()]);
        }, 3);

        return response()->json(['id' => $id], 201);
    }

    public function sellerIndex(Request $request): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageCatalog($request->user()), 403);
        $reviews = DB::table('reviews')->join('products', 'reviews.product_id', '=', 'products.id')
            ->join('users', 'reviews.buyer_id', '=', 'users.id')->where('reviews.seller_id', $shopId)
            ->select('reviews.id', 'reviews.rating', 'reviews.body', 'reviews.seller_reply', 'reviews.created_at', 'users.name as author', 'products.name as product_name')
            ->orderByDesc('reviews.created_at')->paginate(20);

        return response()->json($reviews);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageCatalog($request->user()), 403);
        $data = $request->validate(['reply' => 'required|string|min:3|max:2000']);
        $review = DB::table('reviews')->where('id', $id)->where('seller_id', $shopId)->first();
        abort_unless($review, 404);
        DB::table('reviews')->where('id', $id)->update(['seller_reply' => $data['reply'], 'updated_at' => now()]);

        return response()->json(['status' => 'updated']);
    }

    public function moderationIndex(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'moderator'], true), 403);
        $reports = DB::table('review_reports')->join('reviews', 'review_reports.review_id', '=', 'reviews.id')
            ->join('products', 'reviews.product_id', '=', 'products.id')
            ->where('review_reports.status', 'open')->orderBy('review_reports.created_at')
            ->select('review_reports.id', 'review_reports.review_id', 'review_reports.reason', 'reviews.body', 'reviews.rating', 'reviews.hidden', 'products.name as product_name')->paginate(20);

        return response()->json($reports);
    }

    public function moderate(Request $request, int $id): JsonResponse
    {
        abort_unless(in_array($request->user()->role, ['admin', 'moderator'], true), 403);
        $data = $request->validate(['decision' => 'required|in:hide,dismiss']);
        DB::transaction(function () use ($id, $data): void {
            $report = DB::table('review_reports')->where('id', $id)->lockForUpdate()->first();
            abort_unless($report, 404);
            if ($report->status !== 'open') {
                throw ValidationException::withMessages(['decision' => 'Ce signalement a déjà été traité.']);
            }
            if ($data['decision'] === 'hide') {
                DB::table('reviews')->where('id', $report->review_id)->update(['hidden' => true, 'updated_at' => now()]);
            }
            DB::table('review_reports')->where('id', $id)->update(['status' => $data['decision'] === 'hide' ? 'hidden' : 'dismissed', 'updated_at' => now()]);
        }, 3);

        return response()->json(['status' => 'resolved']);
    }

    public function report(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate(['reason' => 'required|string|min:3|max:500']);
        abort_unless(DB::table('reviews')->where('id', $id)->where('hidden', false)->exists(), 404);
        $inserted = DB::table('review_reports')->insertOrIgnore(['review_id' => $id, 'reporter_id' => $request->user()->id,
            'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now()]);
        if (! $inserted) {
            throw ValidationException::withMessages(['reason' => 'Vous avez déjà signalé cet avis.']);
        }

        return response()->json(['status' => 'reported'], 201);
    }
}
