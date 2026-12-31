<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('buyer_id')->constrained('users');
            $table->foreignId('seller_id')->constrained('users');
            $table->unsignedTinyInteger('rating');
            $table->text('body');
            $table->text('seller_reply')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'product_id']);
            $table->index(['product_id', 'created_at']);
        });
        Schema::create('review_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('review_id')->constrained();
            $table->foreignId('reporter_id')->constrained('users');
            $table->string('reason', 500);
            $table->timestamps();
            $table->unique(['review_id', 'reporter_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_reports');
        Schema::dropIfExists('reviews');
    }
};
