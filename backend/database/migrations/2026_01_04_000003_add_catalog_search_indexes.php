<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->index(['active', 'category_id', 'seller_id'], 'products_active_cat_seller_idx');
        });

        Schema::table('seller_profiles', function (Blueprint $table): void {
            $table->index(['user_id', 'status'], 'seller_profiles_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table): void {
            $table->dropIndex('seller_profiles_user_status_idx');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_active_cat_seller_idx');
        });
    }
};
