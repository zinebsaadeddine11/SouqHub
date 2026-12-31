<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImageTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_owner_can_upload_an_image_and_public_image_requires_approved_product(): void
    {
        Storage::fake('local');
        $seller = User::factory()->create()->refresh();
        $other = User::factory()->create()->refresh();
        DB::table('users')->whereIn('id', [$seller->id, $other->id])->update(['role' => 'seller']);
        $seller->refresh();
        $other->refresh();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Atelier', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Maison', 'slug' => 'maison']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Vase', 'active' => true]);
        $content = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        $file = UploadedFile::fake()->createWithContent('photo.png', $content);
        $this->actingAs($other)->post('/api/v1/seller/products/'.$product.'/image', ['image' => $file])->assertNotFound();
        $this->actingAs($seller)->post('/api/v1/seller/products/'.$product.'/image', ['image' => UploadedFile::fake()->createWithContent('malicious.svg', '<svg/>')])->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->actingAs($seller)->post('/api/v1/seller/products/'.$product.'/image', ['image' => $file])->assertOk();
        $this->get('/api/v1/product-images/'.$product)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        DB::table('products')->where('id', $product)->update(['active' => false]);
        $this->get('/api/v1/product-images/'.$product)->assertNotFound();
    }
}
