<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CheckoutService;
use App\Services\EscrowService;
use App\Services\LedgerService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Services\StockReservationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class MarketplaceFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_login_and_authenticated_profile(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Buyer', 'email' => 'buyer@example.test', 'password' => 'password123'])->assertCreated();
        $this->postJson('/api/v1/auth/login', ['email' => 'buyer@example.test', 'password' => 'password123'])->assertForbidden();
        User::where('email', 'buyer@example.test')->update(['email_verified_at' => now()]);
        $this->postJson('/api/v1/auth/login', ['email' => 'buyer@example.test', 'password' => 'wrong'])->assertUnprocessable();
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'buyer@example.test', 'password' => 'password123'])->assertOk()->assertJsonStructure(['token', 'user']);
        $this->withToken($response->json('token'))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('email', 'buyer@example.test');
    }

    public function test_ledger_rejects_unbalanced_posting(): void
    {
        try {
            app(LedgerService::class)->post('bad', 'Bad', [['account' => 'provider', 'side' => 'debit', 'amount_centimes' => 100, 'sub_order_id' => null], ['account' => 'escrow', 'side' => 'credit', 'amount_centimes' => 99, 'sub_order_id' => null]]);
            $this->fail('Expected rejection.');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount('ledger_entries', 0);
        }
    }

    public function test_ledger_accepts_a_balanced_posting(): void
    {
        app(LedgerService::class)->post('payment-1', 'Payment', [['account' => 'provider', 'side' => 'debit', 'amount_centimes' => 33000, 'sub_order_id' => null], ['account' => 'escrow', 'side' => 'credit', 'amount_centimes' => 33000, 'sub_order_id' => null]]);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertSame(33000, (int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'));
    }

    public function test_checkout_splits_sellers_and_reserves_stock(): void
    {
        $buyer = User::factory()->create();
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $items = [];
        for ($i = 1; $i <= 3; $i++) {
            $seller = User::factory()->create();
            DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => "Shop $i", 'status' => 'approved']);
            $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => "Product $i", 'active' => 1]);
            $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => "SKU-$i", 'price_centimes' => 10000, 'stock_physical' => 5, 'stock_reserved' => 0]);
            $items[] = ['variant_id' => $variant, 'quantity' => 1];
        }
        $response = $this->actingAs($buyer)->postJson('/api/v1/checkout', ['items' => $items])->assertCreated();
        $order = DB::table('orders')->where('id', $response->json('id'))->first();
        $this->assertSame(39000, (int) $order->total_centimes);
        $this->assertDatabaseCount('sub_orders', 3);
        $this->assertDatabaseCount('reservations', 3);
        $this->assertSame(3, (int) DB::table('variants')->sum('stock_reserved'));
    }

    public function test_checkout_preview_uses_server_prices_and_never_creates_an_order(): void
    {
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $seller = User::factory()->create();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Atelier', 'status' => 'approved']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Bowl', 'active' => true]);
        $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'PREVIEW-1', 'price_centimes' => 5000, 'stock_physical' => 2, 'stock_reserved' => 0]);
        $payload = ['items' => [['variant_id' => $variant, 'quantity' => 2, 'price_centimes' => 1]]];
        $this->postJson('/api/v1/checkout/preview', $payload)->assertOk()->assertJsonPath('subtotal_centimes', 10000)
            ->assertJsonPath('sellers.0.seller_name', 'Atelier')->assertJsonPath('shipping_centimes', null)->assertJsonPath('checkout_available', false);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('reservations', 0);
        $payload['items'][0]['quantity'] = 3;
        $this->postJson('/api/v1/checkout/preview', $payload)->assertUnprocessable();
    }

    public function test_signed_payment_webhook_is_idempotent_and_balanced(): void
    {
        config(['services.souqhub.payment_secret' => 'test-secret']);
        $buyer = User::factory()->create();
        $seller = User::factory()->create();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Shop', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Bowl', 'active' => 1]);
        $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'PAY', 'price_centimes' => 30000, 'stock_physical' => 5, 'stock_reserved' => 0]);
        $order = app(CheckoutService::class)->create($buyer->id, [['variant_id' => $variant, 'quantity' => 1]]);
        $payload = json_encode(['event_id' => 'test-event', 'order_id' => $order, 'amount_centimes' => 33000], JSON_THROW_ON_ERROR);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SOUQHUB_SIGNATURE' => hash_hmac('sha256', $payload, 'test-secret')];
        for ($i = 0; $i < 10; $i++) {
            $this->call('POST', '/api/v1/webhooks/payment', [], [], [], $headers, $payload)->assertOk();
        }
        $this->assertDatabaseCount('webhook_events', 1);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('ledger_entries', 5);
        $this->assertSame(33000, (int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'));
        $this->assertSame(33000, (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes'));
        $this->assertSame(22000, (int) DB::table('ledger_entries')->where('account', 'escrow_seller')->value('amount_centimes'));
        $this->assertSame(4, (int) DB::table('variants')->where('id', $variant)->value('stock_physical'));
        $this->assertSame(0, (int) DB::table('variants')->where('id', $variant)->value('stock_reserved'));
        $this->assertSame('confirmed', DB::table('sub_orders')->where('order_id', $order)->value('status'));
    }

    public function test_partial_return_and_dispute_freeze_only_the_affected_seller(): void
    {
        $buyer = User::factory()->create();
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $items = [];
        for ($i = 1; $i <= 3; $i++) {
            $seller = User::factory()->create();
            DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => "Shop $i", 'status' => 'approved']);
            $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => "Product $i", 'active' => 1]);
            $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => "CASE-$i", 'price_centimes' => 15000, 'stock_physical' => 5, 'stock_reserved' => 0]);
            $items[] = ['variant_id' => $variant, 'quantity' => 2];
        }
        $order = app(CheckoutService::class)->create($buyer->id, $items);
        app(PaymentService::class)->capture(['event_id' => 'payment-case', 'order_id' => $order, 'amount_centimes' => 99000]);
        $subs = DB::table('sub_orders')->where('order_id', $order)->orderBy('id')->get();
        DB::table('sub_orders')->where('order_id', $order)->update(['status' => 'delivered', 'delivered_at' => now()]);
        $line = DB::table('order_lines')->where('sub_order_id', $subs[0]->id)->first();
        $return = DB::table('returns')->insertGetId(['order_line_id' => $line->id, 'quantity' => 1, 'reason' => 'Changed mind', 'status' => 'accepted']);
        app(ReturnService::class)->refund($return);
        DB::table('disputes')->insert(['sub_order_id' => $subs[1]->id, 'buyer_id' => $buyer->id, 'reason' => 'Issue', 'status' => 'open']);
        $escrow = app(EscrowService::class);
        $this->assertTrue($escrow->release($subs[0]->id, true));
        $this->assertFalse($escrow->release($subs[1]->id, true));
        $this->assertTrue($escrow->release($subs[2]->id, true));
        $this->assertDatabaseHas('ledger_entries', ['sub_order_id' => $subs[0]->id, 'account' => 'seller_balance', 'side' => 'credit', 'amount_centimes' => 16500]);
        $this->assertDatabaseHas('ledger_entries', ['sub_order_id' => $subs[0]->id, 'account' => 'commission_income', 'side' => 'credit', 'amount_centimes' => 1500]);
        $this->assertSame((int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'), (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes'));
    }

    public function test_seller_approval_and_role_checks(): void
    {
        $buyer = User::factory()->create()->refresh();
        $admin = User::factory()->create();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();
        $this->actingAs($buyer)->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $application = $this->actingAs($buyer)->postJson('/api/v1/seller/apply', ['shop_name' => 'My Shop'])->assertCreated();
        $this->actingAs($admin)->postJson('/api/v1/admin/sellers/'.$application->json('id').'/decision', ['decision' => 'approved'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $buyer->id, 'role' => 'seller']);
    }

    public function test_carrier_rejects_unsigned_events_and_only_allows_correct_transition(): void
    {
        config(['services.souqhub.carrier_secret' => 'carrier-test']);
        $buyer = User::factory()->create();
        $seller = User::factory()->create();
        $order = DB::table('orders')->insertGetId(['buyer_id' => $buyer->id, 'total_centimes' => 100]);
        $sub = DB::table('sub_orders')->insertGetId(['order_id' => $order, 'seller_id' => $seller->id, 'shipping_centimes' => 0, 'status' => 'preparing']);
        $payload = json_encode(['event_id' => 'ship-event', 'sub_order_id' => $sub, 'status' => 'shipped'], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/carrier', [], [], [], ['CONTENT_TYPE' => 'application/json'], $payload)->assertUnauthorized();
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SOUQHUB_SIGNATURE' => hash_hmac('sha256', $payload, 'carrier-test')];
        $this->call('POST', '/api/v1/webhooks/carrier', [], [], [], $headers, $payload)->assertOk();
        $this->call('POST', '/api/v1/webhooks/carrier', [], [], [], $headers, $payload)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertDatabaseHas('sub_orders', ['id' => $sub, 'status' => 'shipped']);
    }

    public function test_late_payment_is_refunded_if_expired_stock_is_no_longer_available(): void
    {
        $buyer = User::factory()->create();
        $seller = User::factory()->create();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Shop', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Bowl', 'active' => 1]);
        $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'LATE', 'price_centimes' => 10000, 'stock_physical' => 1, 'stock_reserved' => 0]);
        $order = app(CheckoutService::class)->create($buyer->id, [['variant_id' => $variant, 'quantity' => 1]]);
        DB::table('reservations')->where('order_id', $order)->update(['expires_at' => now()->subMinute()]);
        $stock = app(StockReservationService::class);
        $this->assertSame(1, $stock->releaseExpired());
        $this->assertSame(0, $stock->releaseExpired());
        DB::table('variants')->where('id', $variant)->update(['stock_physical' => 0]);
        $result = app(PaymentService::class)->capture(['event_id' => 'late-event', 'order_id' => $order, 'amount_centimes' => 13000]);
        $this->assertSame('refunded', $result);
        $this->assertDatabaseHas('sub_orders', ['order_id' => $order, 'status' => 'cancelled']);
        $this->assertSame(0, (int) DB::table('variants')->where('id', $variant)->value('stock_reserved'));
        $this->assertSame((int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'), (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes'));
    }

    public function test_three_seller_purchase_return_and_moderated_dispute_through_api(): void
    {
        config(['services.souqhub.payment_secret' => 'pay-secret', 'services.souqhub.carrier_secret' => 'ship-secret']);
        $buyer = User::factory()->create()->refresh();
        $admin = User::factory()->create();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $items = [];
        $sellers = [];
        for ($i = 1; $i <= 3; $i++) {
            $seller = User::factory()->create();
            DB::table('users')->where('id', $seller->id)->update(['role' => 'seller']);
            $seller->refresh();
            $sellers[] = $seller;
            DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => "Shop $i", 'status' => 'approved']);
            $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => "Product $i", 'active' => 1]);
            $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => "FLOW-$i", 'price_centimes' => 15000, 'stock_physical' => 5, 'stock_reserved' => 0]);
            $items[] = ['variant_id' => $variant, 'quantity' => 2];
        }
        $order = $this->actingAs($buyer)->postJson('/api/v1/checkout', ['items' => $items])->assertCreated()->json('id');
        $payment = json_encode(['event_id' => 'flow-pay', 'order_id' => $order, 'amount_centimes' => 99000], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payment', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SOUQHUB_SIGNATURE' => hash_hmac('sha256', $payment, 'pay-secret')], $payment)->assertOk();
        $subs = DB::table('sub_orders')->where('order_id', $order)->orderBy('id')->get();
        foreach ($subs as $i => $sub) {
            $this->actingAs($sellers[$i])->postJson('/api/v1/seller/orders/'.$sub->id.'/advance', ['status' => 'accepted'])->assertOk();
            $this->actingAs($sellers[$i])->postJson('/api/v1/seller/orders/'.$sub->id.'/advance', ['status' => 'preparing'])->assertOk();
            foreach (['shipped', 'delivered'] as $status) {
                $body = json_encode(['event_id' => "carrier-$sub->id-$status", 'sub_order_id' => $sub->id, 'status' => $status], JSON_THROW_ON_ERROR);
                $this->call('POST', '/api/v1/webhooks/carrier', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SOUQHUB_SIGNATURE' => hash_hmac('sha256', $body, 'ship-secret')], $body)->assertOk();
            }
        }
        $line = DB::table('order_lines')->where('sub_order_id', $subs[0]->id)->first();
        $return = $this->actingAs($buyer)->postJson('/api/v1/lines/'.$line->id.'/returns', ['quantity' => 1, 'reason' => 'Changed mind'])->assertCreated()->json('id');
        $this->actingAs($sellers[0])->postJson('/api/v1/returns/'.$return.'/accept')->assertOk();
        $this->actingAs($sellers[0])->postJson('/api/v1/returns/'.$return.'/receive')->assertOk();
        $dispute = $this->actingAs($buyer)->postJson('/api/v1/sub-orders/'.$subs[1]->id.'/disputes', ['reason' => 'Not as described'])->assertCreated()->json('id');
        $escrow = app(EscrowService::class);
        $this->assertTrue($escrow->release($subs[0]->id, true));
        $this->assertFalse($escrow->release($subs[1]->id, true));
        $this->assertTrue($escrow->release($subs[2]->id, true));
        $this->actingAs($admin)->postJson('/api/v1/admin/disputes/'.$dispute.'/resolve', ['decision' => 'release_seller'])->assertOk();
        $this->assertTrue($escrow->release($subs[1]->id, true));
        $this->assertSame((int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'), (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes'));
    }

    public function test_unpaid_seller_order_can_be_cancelled_before_remaining_payment(): void
    {
        $buyer = User::factory()->create()->refresh();
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $items = [];
        for ($i = 1; $i <= 2; $i++) {
            $seller = User::factory()->create();
            DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => "Shop $i", 'status' => 'approved']);
            $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => "Product $i", 'active' => 1]);
            $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => "CANCEL-$i", 'price_centimes' => 10000, 'stock_physical' => 2, 'stock_reserved' => 0]);
            $items[] = ['variant_id' => $variant, 'quantity' => 1];
        }
        $order = app(CheckoutService::class)->create($buyer->id, $items);
        $subs = DB::table('sub_orders')->where('order_id', $order)->orderBy('id')->get();
        $this->actingAs($buyer)->postJson('/api/v1/sub-orders/'.$subs[0]->id.'/cancel')->assertOk();
        $this->assertSame(13000, (int) DB::table('orders')->where('id', $order)->value('total_centimes'));
        $this->assertDatabaseHas('reservations', ['order_id' => $order, 'variant_id' => $items[0]['variant_id'], 'status' => 'cancelled']);
        $this->assertSame('captured', app(PaymentService::class)->capture(['event_id' => 'partial-cancel', 'order_id' => $order, 'amount_centimes' => 13000]));
        $this->assertDatabaseHas('sub_orders', ['id' => $subs[0]->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('sub_orders', ['id' => $subs[1]->id, 'status' => 'confirmed']);
    }

    public function test_paid_cancellation_refunds_escrow_and_restores_stock(): void
    {
        $buyer = User::factory()->create()->refresh();
        $seller = User::factory()->create();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Shop', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Product', 'active' => 1]);
        $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'PAID-CANCEL', 'price_centimes' => 30000, 'stock_physical' => 2, 'stock_reserved' => 0]);
        $order = app(CheckoutService::class)->create($buyer->id, [['variant_id' => $variant, 'quantity' => 1]]);
        app(PaymentService::class)->capture(['event_id' => 'paid-cancel', 'order_id' => $order, 'amount_centimes' => 33000]);
        $sub = DB::table('sub_orders')->where('order_id', $order)->first();
        $this->actingAs($buyer)->postJson('/api/v1/sub-orders/'.$sub->id.'/cancel')->assertOk();
        $this->assertSame(2, (int) DB::table('variants')->where('id', $variant)->value('stock_physical'));
        $this->assertDatabaseHas('ledger_entries', ['sub_order_id' => $sub->id, 'account' => 'provider', 'side' => 'credit', 'amount_centimes' => 33000]);
        $this->assertSame((int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'), (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes'));
    }

    public function test_cancellation_is_blocked_while_simulated_payment_is_queued(): void
    {
        config(['services.souqhub.payment_secret' => 'test-secret']);
        Queue::fake();
        $buyer = User::factory()->create()->refresh();
        $seller = User::factory()->create();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Shop', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Product', 'active' => 1]);
        $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'QUEUE-CANCEL', 'price_centimes' => 10000, 'stock_physical' => 2, 'stock_reserved' => 0]);
        $order = app(CheckoutService::class)->create($buyer->id, [['variant_id' => $variant, 'quantity' => 1]]);
        $sub = DB::table('sub_orders')->where('order_id', $order)->first();
        $this->actingAs($buyer)->postJson('/api/v1/simulator/payments/'.$order)->assertAccepted();
        $this->actingAs($buyer)->postJson('/api/v1/sub-orders/'.$sub->id.'/cancel')->assertUnprocessable();
        $this->assertDatabaseHas('sub_orders', ['id' => $sub->id, 'status' => 'pending_payment']);
    }

    public function test_mysql_blocks_ledger_update_and_delete(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL triggers.');
        }
        app(LedgerService::class)->post('immutable-test', 'Payment', [['account' => 'provider', 'side' => 'debit', 'amount_centimes' => 100, 'sub_order_id' => null], ['account' => 'escrow', 'side' => 'credit', 'amount_centimes' => 100, 'sub_order_id' => null]]);
        $entry = DB::table('ledger_entries')->first();
        foreach (['update', 'delete'] as $action) {
            try {
                if ($action === 'update') {
                    DB::table('ledger_entries')->where('id', $entry->id)->update(['amount_centimes' => 50]);
                } else {
                    DB::table('ledger_entries')->where('id', $entry->id)->delete();
                }
                $this->fail("Ledger $action should fail.");
            } catch (QueryException) {
                $this->assertDatabaseHas('ledger_entries', ['id' => $entry->id, 'amount_centimes' => 100]);
            }
        }
    }

    public function test_reservation_rolls_back_every_line_when_one_variant_is_out_of_stock(): void
    {
        $seller = User::factory()->create();
        $buyer = User::factory()->create();
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Bowl']);
        $first = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'ONE', 'price_centimes' => 10000, 'stock_physical' => 3, 'stock_reserved' => 0]);
        $second = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'TWO', 'price_centimes' => 10000, 'stock_physical' => 0, 'stock_reserved' => 0]);
        $order = DB::table('orders')->insertGetId(['buyer_id' => $buyer->id, 'total_centimes' => 20000]);
        try {
            app(StockReservationService::class)->reserve($order, [$first => 1, $second => 1]);
            $this->fail('Expected stock failure.');
        } catch (ValidationException) {
            $this->assertSame(0, (int) DB::table('variants')->where('id', $first)->value('stock_reserved'));
            $this->assertDatabaseCount('reservations', 0);
        }
    }
}
