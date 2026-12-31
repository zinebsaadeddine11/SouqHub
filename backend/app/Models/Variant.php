<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\Searchable;

class Variant extends Model
{
    use Searchable;

    public function searchableAs(): string
    {
        return config('scout.prefix').'variants';
    }

    public function shouldBeSearchable(): bool
    {
        return DB::table('products')
            ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('products.id', $this->product_id)
            ->where('products.active', true)
            ->where('seller_profiles.status', 'approved')
            ->exists();
    }

    /** @return array<string,mixed> */
    public function toSearchableArray(): array
    {
        $product = DB::table('products')
            ->join('categories', 'products.category_id', '=', 'categories.id')
            ->join('seller_profiles', 'products.seller_id', '=', 'seller_profiles.user_id')
            ->where('products.id', $this->product_id)
            ->select(
                'products.id as product_id',
                'products.name',
                'products.description',
                'products.image',
                'products.created_at',
                'categories.slug as category',
                'categories.name as category_name',
                'seller_profiles.shop_name as maker'
            )
            ->first();

        return [
            'id' => (int) $this->id,
            'product_id' => (int) ($product->product_id ?? $this->product_id),
            'name' => $product->name ?? '',
            'description' => $product->description ?? '',
            'image' => $product->image ?? null,
            'category' => $product->category ?? '',
            'category_name' => $product->category_name ?? '',
            'maker' => $product->maker ?? '',
            'sku' => $this->sku,
            'price_centimes' => (int) $this->price_centimes,
            'created_at_ts' => $product && $product->created_at ? strtotime((string) $product->created_at) : time(),
        ];
    }
}
