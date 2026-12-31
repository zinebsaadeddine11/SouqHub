<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\EscrowService;
use App\Services\GoogleIdentityVerifier;
use App\Services\ReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AccountAndAfterSalesTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $buyer = User::factory()->create()->refresh();
        $seller = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        DB::table('users')->where('id', $seller->id)->update(['role' => 'seller']);
        $seller->refresh();
        DB::table('seller_profiles')->insert(['user_id' => $seller->id, 'shop_name' => 'Atelier', 'status' => 'approved', 'return_address' => "Atelier\n1 Main Street\nRabat"]);
        $category = DB::table('categories')->insertGetId(['name' => 'Home', 'slug' => 'home']);
        $product = DB::table('products')->insertGetId(['seller_id' => $seller->id, 'category_id' => $category, 'name' => 'Bowl']);
        $variant = DB::table('variants')->insertGetId(['product_id' => $product, 'sku' => 'SAFE', 'price_centimes' => 10000, 'stock_physical' => 1, 'stock_reserved' => 0]);
        $order = DB::table('orders')->insertGetId(['buyer_id' => $buyer->id, 'total_centimes' => 13000]);
        $sub = DB::table('sub_orders')->insertGetId(['order_id' => $order, 'seller_id' => $seller->id, 'status' => 'delivered', 'shipping_centimes' => 3000, 'delivered_at' => now()]);
        $line = DB::table('order_lines')->insertGetId(['sub_order_id' => $sub, 'variant_id' => $variant, 'product_name' => 'Bowl', 'quantity' => 1, 'unit_price_centimes' => 10000, 'commission_basis_points' => 1000]);
        $dispute = DB::table('disputes')->insertGetId(['sub_order_id' => $sub, 'buyer_id' => $buyer->id, 'reason' => 'Issue', 'status' => 'open']);

        return compact('buyer', 'seller', 'outsider', 'line', 'dispute');
    }

    public function test_google_identity_creates_and_reuses_account_but_does_not_auto_link_existing_email(): void
    {
        $this->mock(GoogleIdentityVerifier::class)->shouldReceive('verify')->times(2)->andReturn(['sub' => 'google-123', 'email' => 'new@example.test', 'email_verified' => true, 'name' => 'New Buyer'], ['sub' => 'other-google', 'email' => 'existing@example.test', 'email_verified' => true]);
        User::factory()->create(['email' => 'existing@example.test']);
        $this->postJson('/api/v1/auth/google', ['credential' => 'signed-token'])->assertOk()->assertJsonPath('user.email', 'new@example.test')->assertJsonStructure(['token']);
        $this->postJson('/api/v1/auth/google', ['credential' => 'signed-token'])->assertStatus(409);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_local_app_rejects_legacy_password_login_and_legacy_sessions(): void
    {
        $buyer = User::factory()->create()->refresh();
        $previous = $this->app['env'];
        $this->app['env'] = 'local';
        try {
            $this->postJson('/api/v1/auth/login', ['email' => $buyer->email, 'password' => 'password'])->assertNotFound();
            $this->actingAs($buyer)->getJson('/api/v1/auth/me')->assertUnauthorized();
        } finally {
            $this->app['env'] = $previous;
        }
    }

    public function test_buyer_cannot_access_seller_or_admin_endpoints(): void
    {
        $buyer = User::factory()->create()->refresh();

        $this->actingAs($buyer)->getJson('/api/v1/seller/products')->assertForbidden();
        $this->actingAs($buyer)->getJson('/api/v1/seller/profile')->assertForbidden();
        $this->actingAs($buyer)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_duplicate_seller_application_returns_a_validation_error(): void
    {
        $buyer = User::factory()->create()->refresh();

        $this->actingAs($buyer)->postJson('/api/v1/seller/apply', ['shop_name' => 'Mon atelier'])->assertCreated();
        $this->actingAs($buyer)->postJson('/api/v1/seller/apply', ['shop_name' => 'Mon atelier'])->assertUnprocessable()->assertJsonValidationErrors('shop_name');
        $this->assertDatabaseCount('seller_profiles', 1);
        $this->actingAs($buyer)->getJson('/api/v1/seller/application')->assertOk()->assertJsonPath('application.status', 'pending')->assertJsonPath('application.shop_name', 'Mon atelier');
    }

    public function test_production_checkout_is_unavailable_without_a_real_payment_provider(): void
    {
        $buyer = User::factory()->create()->refresh();
        DB::table('users')->where('id', $buyer->id)->update(['google_sub' => 'production-test']);
        $buyer->refresh();
        $previous = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->actingAs($buyer)->postJson('/api/v1/checkout', ['items' => [['variant_id' => 1, 'quantity' => 1]]])->assertStatus(503);
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('reservations', 0);
        } finally {
            $this->app['env'] = $previous;
        }
    }

    public function test_simulated_financial_actions_are_blocked_in_production(): void
    {
        $f = $this->fixture();
        $sub = DB::table('order_lines')->where('id', $f['line'])->value('sub_order_id');
        $previous = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->assertFalse(app(EscrowService::class)->release($sub, true));
            try {
                app(ReturnService::class)->refund(1);
                $this->fail('A simulated refund must not run in production.');
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
            }
            $this->assertNull(DB::table('sub_orders')->where('id', $sub)->value('released_at'));
            $this->assertDatabaseCount('ledger_entries', 0);
        } finally {
            $this->app['env'] = $previous;
        }
    }

    public function test_private_dispute_attachment_is_available_only_to_participants(): void
    {
        Storage::fake('local');
        $f = $this->fixture();
        $file = UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\nexample\n%%EOF");
        $message = $this->actingAs($f['buyer'])->post('/api/v1/disputes/'.$f['dispute'].'/messages', ['body' => 'Please review', 'attachment' => $file])->assertCreated()->json('id');
        $this->actingAs($f['seller'])->getJson('/api/v1/disputes/'.$f['dispute'].'/messages')->assertOk()->assertJsonPath('0.body', 'Please review');
        $this->actingAs($f['outsider'])->getJson('/api/v1/disputes/'.$f['dispute'].'/messages')->assertForbidden();
        $this->actingAs($f['outsider'])->get('/api/v1/disputes/'.$f['dispute'].'/messages/'.$message.'/attachment')->assertForbidden();
        $this->actingAs($f['seller'])->get('/api/v1/disputes/'.$f['dispute'].'/messages/'.$message.'/attachment')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        DB::table('disputes')->where('id', $f['dispute'])->update(['status' => 'resolved']);
        $this->actingAs($f['buyer'])->postJson('/api/v1/disputes/'.$f['dispute'].'/messages', ['body' => 'Late'])->assertUnprocessable();
    }

    public function test_return_label_contains_escaped_addresses_and_is_private(): void
    {
        $f = $this->fixture();
        $return = $this->actingAs($f['buyer'])->postJson('/api/v1/lines/'.$f['line'].'/returns', ['quantity' => 1, 'reason' => 'Changed mind', 'sender_address' => "Buyer <script>\n2 Street"])->assertCreated()->json('id');
        $this->actingAs($f['seller'])->postJson('/api/v1/returns/'.$return.'/accept')->assertOk();
        $this->actingAs($f['outsider'])->get('/api/v1/returns/'.$return.'/label')->assertForbidden();
        $response = $this->actingAs($f['buyer'])->get('/api/v1/returns/'.$return.'/label')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertSee('SIMULATED RETURN SHIPPING')->assertSee('&lt;script&gt;', false)->assertDontSee('<script>', false);
    }
}
