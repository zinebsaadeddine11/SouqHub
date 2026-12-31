<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Variant;
use App\Support\SellerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SellerCatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageCatalog($request->user()), 403);

        return response()->json(
            DB::table('products')
                ->join('variants', 'products.id', '=', 'variants.product_id')
                ->where('products.seller_id', $shopId)
                ->select('products.id as product_id', 'products.name', 'products.image', 'variants.id', 'variants.sku', 'variants.price_centimes', 'variants.stock_physical', 'variants.stock_reserved')
                ->get()
        );
    }

    public function create(Request $request): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageCatalog($request->user()), 403);
        $data = $request->validate(['name' => 'required|string|max:150', 'category_id' => 'required|integer|exists:categories,id', 'description' => 'nullable|string|max:5000', 'sku' => 'required|string|max:100|unique:variants,sku', 'price_centimes' => 'required|integer|min:1|max:100000000', 'stock_physical' => 'required|integer|min:0|max:1000000']);
        $id = DB::transaction(function () use ($shopId, $data): int {
            $product = DB::table('products')->insertGetId(['seller_id' => $shopId, 'category_id' => $data['category_id'], 'name' => $data['name'], 'description' => $data['description'] ?? null, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => $data['sku'], 'price_centimes' => $data['price_centimes'], 'stock_physical' => $data['stock_physical'], 'stock_reserved' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
        Variant::findOrFail($id)->searchable();

        return response()->json(['id' => $id], 201);
    }

    public function addVariant(Request $request, int $productId): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageCatalog($request->user()), 403);
        $data = $request->validate(['sku' => 'required|string|max:100|unique:variants,sku', 'price_centimes' => 'required|integer|min:1|max:100000000', 'stock_physical' => 'required|integer|min:0|max:1000000', 'attributes' => 'nullable|array']);
        $product = DB::table('products')->where('id', $productId)->where('seller_id', $shopId)->first();
        abort_unless($product, 404);
        $id = DB::table('variants')->insertGetId(['product_id' => $productId, 'sku' => $data['sku'], 'price_centimes' => $data['price_centimes'], 'stock_physical' => $data['stock_physical'], 'stock_reserved' => 0, 'attributes' => json_encode($data['attributes'] ?? [], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        Variant::findOrFail($id)->searchable();

        return response()->json(['id' => $id], 201);
    }

    public function uploadImage(Request $request, int $productId): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageCatalog($request->user()), 403);
        abort_if(app()->environment('production'), 503, 'Le stockage persistant des images est en cours de configuration.');
        $product = DB::table('products')->where('id', $productId)->where('seller_id', $shopId)->first();
        abort_unless($product, 404);
        $request->validate(['image' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120']);
        $stored = Storage::disk('local')->putFileAs('product-images', $request->file('image'), (string) $productId);
        if (! $stored) {
            throw ValidationException::withMessages(['image' => 'Impossible d’enregistrer la photo.']);
        }
        DB::table('products')->where('id', $productId)->update(['image' => '/api/v1/product-images/'.$productId, 'updated_at' => now()]);

        foreach (Variant::where('product_id', $productId)->get() as $variant) {
            $variant->searchable();
        }

        return response()->json(['image' => '/api/v1/product-images/'.$productId]);
    }

    public function image(int $productId): BinaryFileResponse
    {
        $product = DB::table('products')->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('products.id', $productId)->where('products.active', true)->where('seller_profiles.status', 'approved')
            ->where('products.image', '/api/v1/product-images/'.$productId)->exists();
        $path = 'product-images/'.$productId;
        abort_unless($product && Storage::disk('local')->exists($path), 404);
        $mime = Storage::disk('local')->mimeType($path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store']);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageCatalog($request->user()), 403);
        $data = $request->validate(['price_centimes' => 'required|integer|min:1|max:100000000', 'stock_physical' => 'required|integer|min:0|max:1000000']);
        DB::transaction(function () use ($shopId, $id, $data): void {
            $variant = DB::table('variants')->join('products', 'variants.product_id', '=', 'products.id')->where('variants.id', $id)->where('products.seller_id', $shopId)->select('variants.*')->lockForUpdate()->first();
            abort_unless($variant, 404);
            if ($data['stock_physical'] < $variant->stock_reserved) {
                throw ValidationException::withMessages(['stock_physical' => 'Physical stock cannot be less than reserved stock.']);
            }
            DB::table('variants')->where('id', $id)->update(['price_centimes' => $data['price_centimes'], 'stock_physical' => $data['stock_physical'], 'updated_at' => now()]);
        }, 3);
        Variant::findOrFail($id)->searchable();

        return response()->json(['status' => 'updated']);
    }
}
