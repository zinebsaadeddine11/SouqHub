<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->text('shipping_address_encrypted')->nullable();
            $table->string('payment_driver', 40)->nullable();
            $table->string('payment_method', 40)->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->string('payment_status', 40)->default('pending');
            $table->string('idempotency_key', 120)->nullable();
            $table->unique(['buyer_id', 'idempotency_key'], 'orders_buyer_idempotency_unique');
        });

        Schema::table('sub_orders', function (Blueprint $table): void {
            $table->string('payment_method', 40)->nullable();
            $table->string('carrier_name', 80)->nullable();
            $table->string('carrier_tracking_code', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sub_orders', function (Blueprint $table): void {
            $table->dropColumn(['payment_method', 'carrier_name', 'carrier_tracking_code']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique('orders_buyer_idempotency_unique');
            $table->dropColumn([
                'shipping_address_encrypted',
                'payment_driver',
                'payment_method',
                'payment_reference',
                'payment_status',
                'idempotency_key',
            ]);
        });
    }
};
