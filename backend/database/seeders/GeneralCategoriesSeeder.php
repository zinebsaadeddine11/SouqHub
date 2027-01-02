<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class GeneralCategoriesSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'electronics' => 'Électronique',
            'fashion' => 'Mode',
            'home-living' => 'Maison',
            'beauty-care' => 'Beauté et soins',
            'appliances' => 'Électroménager',
            'accessories' => 'Accessoires',
            'sports' => 'Sport et loisirs',
            'books' => 'Livres et culture',
        ] as $slug => $name) {
            DB::table('categories')->insertOrIgnore(['slug' => $slug, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }

        Cache::forget('catalog:categories_list');
        Cache::forget('catalog:categories_by_slug');
    }
}
