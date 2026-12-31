<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VerifiedReviewTest extends TestCase
{
    use RefreshDatabase;

    private function reviewFixture(): array
    {
        $buyer = User::factory()->create()->refresh();
        $seller = User::factory()->create()->refresh();
        $stranger = User::factory()->create()->refresh();
        DB::table('users')->where('id', $seller->id)->update(['role' => 'seller']);
        $seller->refresh();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Atelier', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Maison', 'slug' => 'maison']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Vase']);
        $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'REVIEW-1', 'price_centimes' => 1000, 'stock_physical' => 5]);
        $order = DB::table('orders')->insertGetId(['buyer_id' => $buyer->id, 'total_centimes' => 1000]);
        $sub = DB::table('sub_orders')->insertGetId(['order_id' => $order, 'seller_id' => $seller->id, 'status' => 'shipped', 'shipping_centimes' => 0]);
        $line = DB::table('order_lines')->insertGetId(['sub_order_id' => $sub, 'variant_id' => $variant, 'product_name' => 'Vase', 'quantity' => 1, 'unit_price_centimes' => 1000, 'commission_basis_points' => 1000]);

        return compact('buyer', 'seller', 'stranger', 'order', 'product', 'variant', 'sub', 'line');
    }

    public function test_only_buyer_of_delivered_order_may_review_product_once(): void
    {
        $f = $this->reviewFixture();
        $review = ['rating' => 5, 'body' => 'Très belle pièce'];
        $this->actingAs($f['stranger'])->postJson('/api/v1/lines/'.$f['line'].'/reviews', $review)->assertNotFound();
        $this->actingAs($f['buyer'])->postJson('/api/v1/lines/'.$f['line'].'/reviews', $review)->assertUnprocessable();
        DB::table('sub_orders')->where('id', $f['sub'])->update(['status' => 'delivered']);
        $this->actingAs($f['buyer'])->postJson('/api/v1/lines/'.$f['line'].'/reviews', $review)->assertCreated();
        $this->actingAs($f['buyer'])->postJson('/api/v1/lines/'.$f['line'].'/reviews', $review)->assertUnprocessable();
        $this->assertDatabaseCount('reviews', 1);
        $this->getJson('/api/v1/variants/'.$f['variant'].'/reviews')->assertOk()->assertJsonPath('data.0.rating', 5);
    }

    public function test_seller_reply_and_reports_are_scoped_to_the_correct_users(): void
    {
        $f = $this->reviewFixture();
        DB::table('sub_orders')->where('id', $f['sub'])->update(['status' => 'delivered']);
        $id = $this->actingAs($f['buyer'])->postJson('/api/v1/lines/'.$f['line'].'/reviews', ['rating' => 4, 'body' => 'Très joli'])->assertCreated()->json('id');
        $this->actingAs($f['stranger'])->postJson('/api/v1/reviews/'.$id.'/reply', ['reply' => 'Merci beaucoup'])->assertForbidden();
        $this->actingAs($f['seller'])->postJson('/api/v1/reviews/'.$id.'/reply', ['reply' => 'Merci beaucoup'])->assertOk();
        $this->actingAs($f['stranger'])->postJson('/api/v1/reviews/'.$id.'/report', ['reason' => 'Contenu inapproprié'])->assertCreated();
        $this->actingAs($f['stranger'])->postJson('/api/v1/reviews/'.$id.'/report', ['reason' => 'Contenu inapproprié'])->assertUnprocessable();
        $this->actingAs($f['seller'])->getJson('/api/v1/seller/reviews')->assertOk()->assertJsonPath('data.0.seller_reply', 'Merci beaucoup');
    }

    public function test_moderator_can_hide_reported_review_and_remove_it_from_public_ratings(): void
    {
        $f = $this->reviewFixture();
        $moderator = User::factory()->create()->refresh();
        DB::table('users')->where('id', $moderator->id)->update(['role' => 'moderator']);
        $moderator->refresh();
        DB::table('sub_orders')->where('id', $f['sub'])->update(['status' => 'delivered']);
        $reviewId = $this->actingAs($f['buyer'])->postJson('/api/v1/lines/'.$f['line'].'/reviews', ['rating' => 4, 'body' => 'Très joli'])->assertCreated()->json('id');
        $this->actingAs($f['stranger'])->postJson('/api/v1/reviews/'.$reviewId.'/report', ['reason' => 'Contenu inapproprié'])->assertCreated();
        $reportId = DB::table('review_reports')->value('id');
        $this->actingAs($f['stranger'])->getJson('/api/v1/admin/review-reports')->assertForbidden();
        $this->actingAs($moderator)->getJson('/api/v1/admin/review-reports')->assertOk()->assertJsonPath('data.0.id', $reportId);
        $this->actingAs($moderator)->postJson('/api/v1/admin/review-reports/'.$reportId.'/resolve', ['decision' => 'hide'])->assertOk();
        $this->getJson('/api/v1/variants/'.$f['variant'].'/reviews')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('product_rating.total', 0);
    }

    public function test_public_product_details_are_limited_to_active_products_from_approved_sellers(): void
    {
        $f = $this->reviewFixture();
        $this->getJson('/api/v1/variants/'.$f['variant'])->assertOk()->assertJsonPath('name', 'Vase');
        DB::table('products')->where('id', $f['product'])->update(['active' => false]);
        $this->getJson('/api/v1/variants/'.$f['variant'])->assertNotFound();
        DB::table('products')->where('id', $f['product'])->update(['active' => true]);
        DB::table('seller_profiles')->where('user_id', $f['seller']->id)->update(['status' => 'pending']);
        $this->getJson('/api/v1/variants/'.$f['variant'])->assertNotFound();
    }

    public function test_order_history_includes_seller_details_and_is_private(): void
    {
        $f = $this->reviewFixture();
        $this->actingAs($f['buyer'])->getJson('/api/v1/orders')->assertOk()
            ->assertJsonPath('0.sub_orders.0.seller_name', 'Atelier')
            ->assertJsonPath('0.sub_orders.0.lines.0.product_name', 'Vase');
        $this->actingAs($f['stranger'])->getJson('/api/v1/orders')->assertOk()->assertJsonCount(0);
    }
}
