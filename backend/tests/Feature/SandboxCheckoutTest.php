<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SandboxCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function seedCatalog(): array
    {
        $buyer = User::factory()->create()->refresh();
        $admin = User::factory()->create()->refresh();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();

        $category = DB::table('categories')->insertGetId(['name' => 'Maison', 'slug' => 'maison']);
        $sellers = [];
        $variants = [];

        for ($i = 1; $i <= 2; $i++) {
            $seller = User::factory()->create()->refresh();
            DB::table('users')->where('id', $seller->id)->update(['role' => 'seller']);
            $seller->refresh();
            $sellers[] = $seller;

            DB::table('seller_profiles')->insert([
                'user_id' => $seller->id,
                'shop_name' => "Atelier $i",
                'status' => 'approved',
                'return_address' => "Atelier $i\n10 Rue Mohammed V\nRabat",
            ]);
            $product = DB::table('products')->insertGetId([
                'seller_id' => $seller->id,
                'category_id' => $category,
                'name' => "Pièce $i",
                'active' => true,
            ]);
            $variants[] = DB::table('variants')->insertGetId([
                'product_id' => $product,
                'sku' => "SBX-$i",
                'price_centimes' => 15000,
                'stock_physical' => 10,
                'stock_reserved' => 0,
            ]);
        }

        $addressId = DB::table('addresses')->insertGetId([
            'user_id' => $buyer->id,
            'full_name' => 'Salma Bennani',
            'phone' => '0612345678',
            'address_line' => '24 Avenue Hassan II',
            'city' => 'Casablanca',
            'postal_code' => '20000',
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return compact('buyer', 'admin', 'sellers', 'variants', 'addressId');
    }

    public function test_sandbox_driver_is_always_blocked_in_production(): void
    {
        config(['payments.driver' => 'sandbox']);
        $f = $this->seedCatalog();
        DB::table('users')->where('id', $f['buyer']->id)->update(['google_sub' => 'prod-guard-sub']);
        $f['buyer']->refresh();

        $previous = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->postJson('/api/v1/checkout/preview', [
                'items' => [['variant_id' => $f['variants'][0], 'quantity' => 1]],
            ])->assertOk()->assertJsonPath('checkout_available', false)->assertJsonPath('shipping_centimes', null);

            $this->actingAs($f['buyer'])->postJson('/api/v1/checkout', [
                'items' => [['variant_id' => $f['variants'][0], 'quantity' => 1]],
                'address_id' => $f['addressId'],
                'payment_method' => 'sandbox_card',
            ])->assertStatus(503);
        } finally {
            $this->app['env'] = $previous;
        }
    }

    public function test_sandbox_multi_seller_checkout_idempotency_encrypted_address_escrow_and_partial_refund(): void
    {
        config(['payments.driver' => 'sandbox']);
        $f = $this->seedCatalog();

        $items = [
            ['variant_id' => $f['variants'][0], 'quantity' => 2],
            ['variant_id' => $f['variants'][1], 'quantity' => 1],
        ];

        $this->postJson('/api/v1/checkout/preview', ['items' => $items])
            ->assertOk()
            ->assertJsonPath('checkout_available', true)
            ->assertJsonPath('payment_driver', 'sandbox')
            ->assertJsonPath('subtotal_centimes', 45000)
            ->assertJsonPath('shipping_centimes', 6000)
            ->assertJsonPath('total_centimes', 51000);

        // Double-click protection via idempotency key
        $payload = [
            'items' => $items,
            'address_id' => $f['addressId'],
            'payment_method' => 'sandbox_card',
            'idempotency_key' => 'click-once-123',
        ];
        $first = $this->actingAs($f['buyer'])->postJson('/api/v1/checkout', $payload)->assertCreated();
        $orderId = $first->json('id');
        $first->assertJsonPath('payment.driver', 'sandbox')
            ->assertJsonPath('payment.requires_3ds', true)
            ->assertJsonPath('idempotent_replay', false);

        $second = $this->actingAs($f['buyer'])->postJson('/api/v1/checkout', $payload)->assertOk();
        $second->assertJsonPath('id', $orderId)->assertJsonPath('idempotent_replay', true);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(2, (int) DB::table('variants')->where('id', $f['variants'][0])->value('stock_reserved'));

        // Address is encrypted at rest and never plaintext
        $orderRow = DB::table('orders')->where('id', $orderId)->first();
        $this->assertNotNull($orderRow->shipping_address_encrypted);
        $this->assertStringNotContainsString('Salma Bennani', $orderRow->shipping_address_encrypted);
        $decrypted = json_decode(Crypt::decryptString($orderRow->shipping_address_encrypted), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Casablanca', $decrypted['city']);

        // Confirm Sandbox 3DS twice (idempotent)
        $this->actingAs($f['buyer'])->postJson('/api/v1/payments/sandbox/'.$orderId.'/confirm', ['outcome' => 'authorized'])
            ->assertOk()
            ->assertJsonPath('status', 'captured');
        $this->actingAs($f['buyer'])->postJson('/api/v1/payments/sandbox/'.$orderId.'/confirm', ['outcome' => 'authorized'])
            ->assertOk()
            ->assertJsonPath('capture_result', 'duplicate');

        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertSame(51000, (int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'));
        $this->assertSame(51000, (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes'));

        // Advance and deliver both sub-orders via sandbox carrier
        $subs = DB::table('sub_orders')->where('order_id', $orderId)->orderBy('id')->get();
        foreach ($subs as $i => $sub) {
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/seller/orders/'.$sub->id.'/advance', ['status' => 'accepted'])->assertOk();
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/seller/orders/'.$sub->id.'/advance', ['status' => 'preparing'])->assertOk();
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/sandbox/carrier/'.$sub->id, ['status' => 'shipped'])->assertOk();
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/sandbox/carrier/'.$sub->id, ['status' => 'delivered'])->assertOk();
        }

        // Partial return on seller 1 (1 of 2 units)
        $line = DB::table('order_lines')->where('sub_order_id', $subs[0]->id)->first();
        $returnId = $this->actingAs($f['buyer'])->postJson('/api/v1/lines/'.$line->id.'/returns', [
            'quantity' => 1,
            'reason' => 'Taille inadaptée',
            'sender_address' => 'Salma Bennani, Casablanca',
        ])->assertCreated()->json('id');
        $this->actingAs($f['sellers'][0])->postJson('/api/v1/returns/'.$returnId.'/accept')->assertOk();
        $this->actingAs($f['sellers'][0])->postJson('/api/v1/returns/'.$returnId.'/receive')->assertOk()->assertJsonPath('status', 'refunded');

        // Admin runs Sandbox J+7 escrow release
        $this->actingAs($f['admin'])->postJson('/api/v1/admin/sandbox/release-escrow')
            ->assertOk()
            ->assertJsonPath('released_count', 2);

        $this->assertSame(
            (int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'),
            (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes')
        );
    }

    public function test_sandbox_3ds_failure_releases_stock_reservation_immediately(): void
    {
        config(['payments.driver' => 'sandbox']);
        $f = $this->seedCatalog();

        $orderId = $this->actingAs($f['buyer'])->postJson('/api/v1/checkout', [
            'items' => [['variant_id' => $f['variants'][0], 'quantity' => 3]],
            'address_id' => $f['addressId'],
            'payment_method' => 'sandbox_card',
        ])->assertCreated()->json('id');

        $this->assertSame(3, (int) DB::table('variants')->where('id', $f['variants'][0])->value('stock_reserved'));

        $this->actingAs($f['buyer'])->postJson('/api/v1/payments/sandbox/'.$orderId.'/confirm', ['outcome' => 'failed'])
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        $this->assertSame(0, (int) DB::table('variants')->where('id', $f['variants'][0])->value('stock_reserved'));
        $this->assertSame(10, (int) DB::table('variants')->where('id', $f['variants'][0])->value('stock_physical'));
        $this->assertDatabaseHas('sub_orders', ['order_id' => $orderId, 'status' => 'cancelled']);
    }

    public function test_sandbox_cod_settles_ledger_when_carrier_confirms_delivery(): void
    {
        config(['payments.driver' => 'sandbox']);
        $f = $this->seedCatalog();

        $res = $this->actingAs($f['buyer'])->postJson('/api/v1/checkout', [
            'items' => [['variant_id' => $f['variants'][0], 'quantity' => 1]],
            'address_id' => $f['addressId'],
            'payment_method' => 'cod',
        ])->assertCreated();

        $orderId = $res->json('id');
        $res->assertJsonPath('payment.method', 'cod')->assertJsonPath('payment.requires_3ds', false);
        $this->assertSame(9, (int) DB::table('variants')->where('id', $f['variants'][0])->value('stock_physical'));
        $this->assertDatabaseCount('ledger_entries', 0);

        $subId = (int) DB::table('sub_orders')->where('order_id', $orderId)->value('id');
        $this->actingAs($f['sellers'][0])->postJson('/api/v1/seller/orders/'.$subId.'/advance', ['status' => 'accepted'])->assertOk();
        $this->actingAs($f['sellers'][0])->postJson('/api/v1/seller/orders/'.$subId.'/advance', ['status' => 'preparing'])->assertOk();
        $this->actingAs($f['sellers'][0])->postJson('/api/v1/sandbox/carrier/'.$subId, ['status' => 'shipped'])->assertOk();
        $this->actingAs($f['sellers'][0])->postJson('/api/v1/sandbox/carrier/'.$subId, ['status' => 'delivered'])->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'payment_status' => 'captured']);
        $this->assertSame(18000, (int) DB::table('ledger_entries')->where('side', 'debit')->sum('amount_centimes'));
        $this->assertSame(18000, (int) DB::table('ledger_entries')->where('side', 'credit')->sum('amount_centimes'));
    }

    public function test_admin_escrow_release_endpoints_report_zero_waiting_blocked_and_released_counts(): void
    {
        config(['payments.driver' => 'sandbox']);
        $f = $this->seedCatalog();

        // Empty state: 0 delivered sub-orders
        $this->actingAs($f['admin'])->postJson('/api/v1/admin/escrow/release')
            ->assertOk()
            ->assertJson([
                'released_count' => 0,
                'pending_delivered_count' => 0,
                'waiting_7d_count' => 0,
                'blocked_count' => 0,
            ]);

        $this->actingAs($f['admin'])->postJson('/api/v1/admin/sandbox/release-escrow')
            ->assertOk()
            ->assertJson([
                'released_count' => 0,
                'pending_delivered_count' => 0,
                'waiting_7d_count' => 0,
                'blocked_count' => 0,
            ]);

        // Create and deliver a 2-seller order
        $orderId = $this->actingAs($f['buyer'])->postJson('/api/v1/checkout', [
            'items' => [
                ['variant_id' => $f['variants'][0], 'quantity' => 1],
                ['variant_id' => $f['variants'][1], 'quantity' => 1],
            ],
            'address_id' => $f['addressId'],
            'payment_method' => 'sandbox_card',
        ])->assertCreated()->json('id');

        $this->actingAs($f['buyer'])->postJson('/api/v1/payments/sandbox/'.$orderId.'/confirm', ['outcome' => 'authorized'])->assertOk();
        $subs = DB::table('sub_orders')->where('order_id', $orderId)->orderBy('id')->get();
        foreach ($subs as $i => $sub) {
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/seller/orders/'.$sub->id.'/advance', ['status' => 'accepted'])->assertOk();
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/seller/orders/'.$sub->id.'/advance', ['status' => 'preparing'])->assertOk();
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/sandbox/carrier/'.$sub->id, ['status' => 'shipped'])->assertOk();
            $this->actingAs($f['sellers'][$i])->postJson('/api/v1/sandbox/carrier/'.$sub->id, ['status' => 'delivered'])->assertOk();
        }

        // Open dispute on sub_order #1 blocks only #1; #2 is just waiting for J+7
        $this->actingAs($f['buyer'])->postJson('/api/v1/sub-orders/'.$subs[0]->id.'/disputes', ['reason' => 'Colis endommagé'])->assertCreated();

        // Standard J+7 release reports 0 released, 1 waiting 7d, 1 blocked
        $this->actingAs($f['admin'])->postJson('/api/v1/admin/escrow/release')
            ->assertOk()
            ->assertJson([
                'released_count' => 0,
                'pending_delivered_count' => 2,
                'waiting_7d_count' => 1,
                'blocked_count' => 1,
            ]);

        // Sandbox immediate release releases #2 while #1 stays blocked
        $this->actingAs($f['admin'])->postJson('/api/v1/admin/sandbox/release-escrow')
            ->assertOk()
            ->assertJson([
                'released_count' => 1,
                'pending_delivered_count' => 2,
                'waiting_7d_count' => 0,
                'blocked_count' => 1,
            ]);
    }
}
