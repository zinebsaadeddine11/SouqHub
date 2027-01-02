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
        $this->call(GeneralCategoriesSeeder::class);
        foreach ([['Buyer', 'buyer@souqhub.test', 'buyer'], ['Administrator', 'admin@souqhub.test', 'admin'], ['Sanaa', 'sanaa@souqhub.test', 'seller'], ['Zina', 'zina@souqhub.test', 'seller'], ['Atlas', 'atlas@souqhub.test', 'seller']] as [$name,$email,$role]) {
            if (! User::where('email', $email)->exists()) {
                $user = new User;
                $user->forceFill(['name' => $name, 'email' => $email, 'password' => 'password123', 'role' => $role])->save();
            }
        }
        $electronics = DB::table('categories')->where('slug', 'electronics')->value('id');
        $fashion = DB::table('categories')->where('slug', 'fashion')->value('id');
        $appliances = DB::table('categories')->where('slug', 'appliances')->value('id');
        foreach ([['sanaa@souqhub.test', 'Boutique Démo Tech', 'Casque audio — exemple', $electronics, '/images/placeholder.svg', 28000, 'DEMO-HEADPHONES-01'], ['zina@souqhub.test', 'Boutique Démo Mode', 'T-shirt — exemple', $fashion, '/images/placeholder.svg', 19500, 'DEMO-SHIRT-01'], ['atlas@souqhub.test', 'Boutique Démo Maison', 'Bouilloire — exemple', $appliances, '/images/placeholder.svg', 16000, 'DEMO-KETTLE-01']] as [$email,$shop,$name,$category,$image,$price,$sku]) {
            $seller = User::where('email', $email)->firstOrFail();
            if (! DB::table('seller_profiles')->where('user_id', $seller->id)->exists()) {
                DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => $shop, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
            }
            $variant = DB::table('variants')->where('sku', $sku)->first();
            if (! $variant) {
                $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => $name, 'description' => 'Produit fictif réservé au développement local.', 'image' => $image, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('variants')->insert(['product_id' => $product, 'sku' => $sku, 'price_centimes' => $price, 'stock_physical' => 100, 'stock_reserved' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $this->call(SellerKycSeeder::class);
    }
}
