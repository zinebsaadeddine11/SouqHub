<?php

namespace Tests\Feature;

use Database\Seeders\GeneralCategoriesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GeneralCategoriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_categories_are_idempotent_and_do_not_create_demo_products(): void
    {
        DB::table('categories')->insert(['name' => 'Existing name', 'slug' => 'home-living']);
        $this->seed(GeneralCategoriesSeeder::class);
        $this->seed(GeneralCategoriesSeeder::class);

        $this->assertDatabaseCount('categories', 8);
        $this->assertDatabaseHas('categories', ['name' => 'Existing name', 'slug' => 'home-living']);
        $this->assertDatabaseHas('categories', ['slug' => 'electronics']);
        $this->assertDatabaseHas('categories', ['slug' => 'fashion']);
        $this->assertDatabaseHas('categories', ['slug' => 'appliances']);
        $this->assertDatabaseCount('products', 0);
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonFragment(['slug' => 'electronics']);
    }
}
