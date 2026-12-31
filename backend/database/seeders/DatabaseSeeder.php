<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Demo seeder is disabled in production.');
        }
        foreach ([['Buyer', 'buyer@souqhub.test', 'buyer'], ['Administrator', 'admin@souqhub.test', 'admin'], ['Sanaa', 'sanaa@souqhub.test', 'seller'], ['Zina', 'zina@souqhub.test', 'seller'], ['Atlas', 'atlas@souqhub.test', 'seller']] as [$name,$email,$role]) {
            if (! User::where('email', $email)->exists()) {
                $user = new User;
                $user->forceFill(['name' => $name, 'email' => $email, 'password' => 'password123', 'role' => $role])->save();
            }
        }
        $home = DB::table('categories')->where('slug', 'home-living')->value('id') ?? DB::table('categories')->insertGetId(['name' => 'Home & living', 'slug' => 'home-living', 'created_at' => now(), 'updated_at' => now()]);
        $accessories = DB::table('categories')->where('slug', 'accessories')->value('id') ?? DB::table('categories')->insertGetId(['name' => 'Accessories', 'slug' => 'accessories', 'created_at' => now(), 'updated_at' => now()]);
        $beauty = DB::table('categories')->where('slug', 'beauty-care')->value('id') ?? DB::table('categories')->insertGetId(['name' => 'Beauty & care', 'slug' => 'beauty-care', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['sanaa@souqhub.test', 'Atelier Sanaa', 'The Everyday Bowl', $home, '/images/bowl.jpg', 28000, 'BOWL-01'], ['zina@souqhub.test', 'Maison Zina', 'Woven Market Tote', $accessories, '/images/tote.jpg', 19500, 'TOTE-01'], ['atlas@souqhub.test', 'Botanica Atlas', 'Amber Ritual Oil', $beauty, '/images/oil.jpg', 16000, 'OIL-01']] as [$email,$shop,$name,$category,$image,$price,$sku]) {
            $seller = User::where('email', $email)->firstOrFail();
            if (! DB::table('seller_profiles')->where('user_id', $seller->id)->exists()) {
                DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => $shop, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
            }
            $variant = DB::table('variants')->where('sku', $sku)->first();
            if (! $variant) {
                $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => $name, 'description' => 'A thoughtful find from an independent maker.', 'image' => $image, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('variants')->insert(['product_id' => $product, 'sku' => $sku, 'price_centimes' => $price, 'stock_physical' => 100, 'stock_reserved' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $this->call(SellerKycSeeder::class);
    }
}
