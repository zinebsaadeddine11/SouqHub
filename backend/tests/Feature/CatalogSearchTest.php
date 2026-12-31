<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_supports_filtering_sorting_and_suggestions(): void
    {
        $seller = User::factory()->create()->refresh();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Atelier Fes', 'status' => 'approved']);
        $catA = DB::table('categories')->insertGetId(['name' => 'Maison', 'slug' => 'home-living']);
        $catB = DB::table('categories')->insertGetId(['name' => 'Beauté', 'slug' => 'beauty-care']);

        $p1 = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $catA, 'name' => 'Bol en céramique', 'active' => true]);
        $p2 = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $catB, 'name' => 'Huile argan bio', 'active' => true]);

        DB::table('variants')->insert(['product_id' => $p1, 'sku' => 'CER-1', 'price_centimes' => 28000, 'stock_physical' => 5, 'stock_reserved' => 0]);
        DB::table('variants')->insert(['product_id' => $p2, 'sku' => 'ARG-1', 'price_centimes' => 12000, 'stock_physical' => 5, 'stock_reserved' => 0]);

        $this->getJson('/api/v1/products?sort=price_asc')
            ->assertOk()
            ->assertJsonPath('data.0.sku', 'ARG-1')
            ->assertJsonPath('data.1.sku', 'CER-1');

        $this->getJson('/api/v1/products?category=home-living&min_price=20000')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sku', 'CER-1');

        $this->getJson('/api/v1/products/suggest?q=Bol')
            ->assertOk()
            ->assertJsonPath('suggestions.0.name', 'Bol en céramique');
    }
}
