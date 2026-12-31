<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GoogleIdentityVerifier;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CollaboratorAndFinanceExportTest extends TestCase
{
    use RefreshDatabase;

    private function shopFixture(): array
    {
        $seller = User::factory()->create(['email' => 'owner@shop.test'])->refresh();
        DB::table('users')->where('id', $seller->id)->update(['role' => 'seller']);
        $seller->refresh();
        DB::table('seller_profiles')->insert([
            'user_id' => $seller->id,
            'shop_name' => 'Atelier Team',
            'status' => 'approved',
        ]);
        $category = DB::table('categories')->insertGetId(['name' => 'Maison', 'slug' => 'maison']);
        $product = DB::table('products')->insertGetId([
            'seller_id' => $seller->id,
            'category_id' => $category,
            'name' => 'Vase Team',
            'active' => true,
        ]);
        $variant = DB::table('variants')->insertGetId([
            'product_id' => $product,
            'sku' => 'TEAM-1',
            'price_centimes' => 10000,
            'stock_physical' => 10,
            'stock_reserved' => 0,
        ]);

        $buyer = User::factory()->create()->refresh();
        $order = DB::table('orders')->insertGetId(['buyer_id' => $buyer->id, 'total_centimes' => 13000]);
        $sub = DB::table('sub_orders')->insertGetId([
            'order_id' => $order,
            'seller_id' => $seller->id,
            'status' => 'confirmed',
            'shipping_centimes' => 3000,
        ]);

        return compact('seller', 'category', 'product', 'variant', 'buyer', 'order', 'sub');
    }

    public function test_shop_collaborator_granular_permissions_catalog_vs_orders_and_removal(): void
    {
        $f = $this->shopFixture();
        $catUser = User::factory()->create(['email' => 'cat@shop.test'])->refresh();
        $ordUser = User::factory()->create(['email' => 'ord@shop.test'])->refresh();

        $catCollab = $this->actingAs($f['seller'])->postJson('/api/v1/seller/collaborators', [
            'email' => 'cat@shop.test',
            'permission' => 'catalog',
        ])->assertCreated();
        $this->actingAs($f['seller'])->postJson('/api/v1/seller/collaborators', [
            'email' => 'ord@shop.test',
            'permission' => 'orders',
        ])->assertCreated();

        $catUser->refresh();
        $ordUser->refresh();
        $this->assertSame('collaborator', $catUser->role);
        $this->assertSame('collaborator', $ordUser->role);

        // Catalog collaborator: allowed on products/variants, forbidden on orders/team/checkout
        $this->actingAs($catUser)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('seller_permission', 'catalog');
        $this->actingAs($catUser)->getJson('/api/v1/seller/products')->assertOk()->assertJsonCount(1);
        $this->actingAs($catUser)->patchJson('/api/v1/seller/variants/'.$f['variant'], [
            'price_centimes' => 12000,
            'stock_physical' => 8,
        ])->assertOk();
        $this->actingAs($catUser)->getJson('/api/v1/seller/orders')->assertForbidden();
        $this->actingAs($catUser)->postJson('/api/v1/seller/orders/'.$f['sub'].'/advance', ['status' => 'accepted'])->assertForbidden();
        $this->actingAs($catUser)->getJson('/api/v1/seller/collaborators')->assertForbidden();
        $this->actingAs($catUser)->getJson('/api/v1/orders')->assertForbidden();

        // Orders collaborator: allowed on orders/advance, forbidden on catalog/team/checkout
        $this->actingAs($ordUser)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('seller_permission', 'orders');
        $this->actingAs($ordUser)->getJson('/api/v1/seller/orders')->assertOk()->assertJsonCount(1);
        $this->actingAs($ordUser)->postJson('/api/v1/seller/orders/'.$f['sub'].'/advance', ['status' => 'accepted'])->assertOk();
        $this->actingAs($ordUser)->getJson('/api/v1/seller/products')->assertForbidden();
        $this->actingAs($ordUser)->postJson('/api/v1/seller/products', [
            'name' => 'Blocked',
            'category_id' => $f['category'],
            'sku' => 'BLK-1',
            'price_centimes' => 5000,
            'stock_physical' => 2,
        ])->assertForbidden();
        $this->actingAs($ordUser)->getJson('/api/v1/seller/collaborators')->assertForbidden();

        // Removing collaborator reverts role back to buyer
        $this->actingAs($f['seller'])->deleteJson('/api/v1/seller/collaborators/'.$catCollab->json('id'))->assertOk();
        $catUser->refresh();
        $this->assertSame('buyer', $catUser->role);
        $this->actingAs($catUser)->getJson('/api/v1/seller/products')->assertForbidden();
    }

    public function test_pending_collaborator_invite_links_automatically_on_google_signin(): void
    {
        $f = $this->shopFixture();
        $this->actingAs($f['seller'])->postJson('/api/v1/seller/collaborators', [
            'email' => 'future-collab@gmail.com',
            'permission' => 'orders',
        ])->assertCreated();

        $this->mock(GoogleIdentityVerifier::class)->shouldReceive('verify')->once()->andReturn([
            'sub' => 'google-collab-sub',
            'email' => 'future-collab@gmail.com',
            'email_verified' => true,
            'name' => 'Future Collab',
        ]);

        $this->postJson('/api/v1/auth/google', ['credential' => 'valid'])
            ->assertOk()
            ->assertJsonPath('user.role', 'collaborator')
            ->assertJsonPath('user.seller_permission', 'orders');
    }

    public function test_operator_dashboard_isolation_and_ledger_csv_export_rbac(): void
    {
        app(LedgerService::class)->post('csv-ref-1', '=1+1 InjectionTest', [
            ['account' => 'provider', 'side' => 'debit', 'amount_centimes' => 15000, 'sub_order_id' => null],
            ['account' => 'escrow_seller', 'side' => 'credit', 'amount_centimes' => 15000, 'sub_order_id' => null],
        ]);

        $buyer = User::factory()->create()->refresh();
        $moderator = User::factory()->create()->refresh();
        DB::table('users')->where('id', $moderator->id)->update(['role' => 'moderator']);
        $moderator->refresh();

        $finance = User::factory()->create()->refresh();
        DB::table('users')->where('id', $finance->id)->update(['role' => 'finance']);
        $finance->refresh();

        $admin = User::factory()->create()->refresh();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();

        // Moderator gets sellers/disputes, NO financial fields and NO CSV export
        $this->actingAs($moderator)->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('ledger_debits', null)
            ->assertJsonPath('ledger_credits', null)
            ->assertJsonPath('escrow_summary', null);
        $this->actingAs($moderator)->postJson('/api/v1/admin/escrow/release')->assertForbidden();
        $this->actingAs($moderator)->get('/api/v1/admin/ledger/export')->assertForbidden();

        // Finance gets financial metrics + CSV export, NO sellers/disputes
        $this->actingAs($finance)->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('ledger_debits', 15000)
            ->assertJsonPath('ledger_credits', 15000)
            ->assertJsonPath('sellers', [])
            ->assertJsonPath('disputes', []);
        $this->actingAs($finance)->get('/api/v1/admin/ledger/export')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Admin can export CSV with formula injection neutralized
        $csvResponse = $this->actingAs($admin)->get('/api/v1/admin/ledger/export')->assertOk();
        $content = $csvResponse->streamedContent();
        $this->assertStringContainsString('transaction_id,reference,description', $content);
        $this->assertStringContainsString('csv-ref-1', $content);
        $this->assertStringContainsString("'=1+1 InjectionTest", $content);
        $this->assertStringContainsString('150.00', $content);

        // Buyer forbidden
        $this->actingAs($buyer)->get('/api/v1/admin/ledger/export')->assertForbidden();
    }
}
