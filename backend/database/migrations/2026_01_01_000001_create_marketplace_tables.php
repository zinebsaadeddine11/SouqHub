<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role')->default('buyer');
        });
        Schema::create('seller_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->string('shop_name');
            $table->string('status')->default('pending');
            $table->text('decision_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories');
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seller_id')->constrained('users');
            $table->foreignId('category_id')->constrained();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('image')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->string('sku')->unique();
            $table->unsignedBigInteger('price_centimes');
            $table->unsignedInteger('stock_physical');
            $table->unsignedInteger('stock_reserved')->default(0);
            $table->json('attributes')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('buyer_id')->constrained('users');
            $table->unsignedBigInteger('total_centimes');
            $table->timestamps();
        });
        Schema::create('sub_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('seller_id')->constrained('users');
            $table->string('status')->default('pending_payment');
            $table->unsignedBigInteger('shipping_centimes');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'seller_id']);
        });
        Schema::create('order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sub_order_id')->constrained();
            $table->foreignId('variant_id')->constrained();
            $table->string('product_name');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('refunded_quantity')->default(0);
            $table->unsignedBigInteger('unit_price_centimes');
            $table->unsignedInteger('commission_basis_points');
            $table->timestamps();
        });
        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('variant_id')->constrained();
            $table->unsignedInteger('quantity');
            $table->string('status')->default('active');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
        Schema::create('ledger_transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->string('description');
            $table->timestamps();
        });
        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ledger_transaction_id')->constrained();
            $table->foreignId('sub_order_id')->nullable()->constrained();
            $table->string('account');
            $table->enum('side', ['debit', 'credit']);
            $table->unsignedBigInteger('amount_centimes');
            $table->timestamps();
        });
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('source');
            $table->json('payload');
            $table->timestamps();
        });
        Schema::create('returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_line_id')->constrained();
            $table->unsignedInteger('quantity');
            $table->string('reason');
            $table->string('status')->default('requested');
            $table->timestamps();
        });
        Schema::create('disputes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sub_order_id')->constrained();
            $table->foreignId('buyer_id')->constrained('users');
            $table->text('reason');
            $table->string('status')->default('open');
            $table->string('decision')->nullable();
            $table->timestamps();
        });
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER ledger_entries_no_update BEFORE UPDATE ON ledger_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger entries are immutable'");
            DB::unprepared("CREATE TRIGGER ledger_entries_no_delete BEFORE DELETE ON ledger_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger entries are immutable'");
        }
    }

    public function down(): void
    {
        foreach (['disputes', 'returns', 'webhook_events', 'ledger_entries', 'ledger_transactions', 'reservations', 'order_lines', 'sub_orders', 'orders', 'variants', 'products', 'categories', 'seller_profiles'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('role');
        });
    }
};
