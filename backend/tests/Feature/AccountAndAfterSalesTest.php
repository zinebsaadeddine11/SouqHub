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
use Illuminate\Support\Facades\Mail;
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
            $this->postJson('/api/v1/auth/login', ['email' => $buyer->email, 'password' => 'password'])->assertUnprocessable();
            $this->actingAs($buyer)->getJson('/api/v1/auth/me')->assertUnauthorized();
        } finally {
            $this->app['env'] = $previous;
        }
    }

    public function test_password_accounts_can_register_sign_in_and_access_their_session(): void
    {
        $previous = $this->app['env'];
        $this->app['env'] = 'local';

        try {
            $this->postJson('/api/v1/auth/register', [
                'name' => 'Buyer', 'email' => 'BUYER@example.test', 'password' => 'strong-password',
            ])->assertCreated()->assertJsonMissingPath('token');
            $this->postJson('/api/v1/auth/login', ['email' => 'buyer@example.test', 'password' => 'strong-password'])->assertForbidden();
            $transport = Mail::mailer()->getSymfonyTransport();
            $body = $transport->messages()->last()->getOriginalMessage()->getTextBody();
            preg_match('/\b[0-9]{6}\b/', $body, $matches);
            $this->assertNotEmpty($matches[0] ?? null);
            $this->postJson('/api/v1/auth/verification/code', ['email' => 'buyer@example.test', 'code' => $matches[0]])->assertOk();
            $this->postJson('/api/v1/auth/verification/code', ['email' => 'buyer@example.test', 'code' => $matches[0]])->assertUnprocessable();
            $token = $this->postJson('/api/v1/auth/login', ['email' => 'buyer@example.test', 'password' => 'strong-password'])->assertOk()->json('token');
            $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('role', 'buyer');
            $this->postJson('/api/v1/auth/login', ['email' => 'buyer@example.test', 'password' => 'wrong-password'])->assertUnprocessable();
            $this->postJson('/api/v1/auth/login', ['email' => 'BUYER@example.test', 'password' => 'strong-password'])->assertOk()->assertJsonStructure(['token']);
            $this->postJson('/api/v1/auth/register', ['name' => 'Other', 'email' => 'buyer@example.test', 'password' => 'strong-password'])->assertUnprocessable();
        } finally {
            $this->app['env'] = $previous;
        }
    }

    public function test_password_reset_uses_single_use_expiring_token_and_revokes_sessions(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.test', 'password_login_enabled' => true, 'email_verified_at' => now()]);
        $token = $user->createToken('marketplace')->plainTextToken;
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'reset@example.test'])->assertOk();
        $body = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
        preg_match('~https?://[^\s]+~', $body, $matches);
        $this->assertNotEmpty($matches[0] ?? null);
        parse_str((string) parse_url($matches[0], PHP_URL_QUERY), $query);
        $data = ['email' => $user->email, 'token' => $query['token'], 'password' => 'new-password', 'password_confirmation' => 'new-password'];
        $this->postJson('/api/v1/auth/reset-password', array_merge($data, ['token' => 'invalid']))->assertUnprocessable();
        $this->postJson('/api/v1/auth/reset-password', $data)->assertOk();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/reset-password', $data)->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'new-password'])->assertOk();
    }

    public function test_verification_code_and_password_reset_link_expire(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Buyer', 'email' => 'expiry@example.test', 'password' => 'strong-password'])->assertCreated();
        $body = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
        preg_match('/\b[0-9]{6}\b/', $body, $matches);
        $this->assertNotEmpty($matches[0] ?? null);
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/verification/code', ['email' => 'expiry@example.test', 'code' => $matches[0]])->assertUnprocessable();
        $user = User::where('email', 'expiry@example.test')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
        $body = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
        preg_match('~https?://[^\s]+~', $body, $reset);
        parse_str((string) parse_url($reset[0], PHP_URL_QUERY), $query);
        $this->travel(61)->minutes();
        $this->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $query['token'], 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertUnprocessable();
    }

    public function test_verification_code_limits_attempts_even_after_resend(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Buyer', 'email' => 'attempts@example.test', 'password' => 'strong-password'])->assertCreated();
        $body = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
        preg_match('/\b[0-9]{6}\b/', $body, $matches);
        $code = $matches[0];
        $wrong = $code === '000000' ? '111111' : '000000';
        $user = User::where('email', 'attempts@example.test')->firstOrFail();
        $record = DB::table('email_verification_codes')->where('user_id', $user->id)->first();
        $this->assertNotSame($code, $record->code_hash);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/verification/code', ['email' => $user->email, 'code' => $wrong])->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/verification/resend', ['email' => $user->email])->assertOk();
        $this->postJson('/api/v1/auth/verification/code', ['email' => $user->email, 'code' => $code])->assertUnprocessable();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/verification/resend', ['email' => $user->email])->assertOk();
        $body = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
        preg_match('/\b[0-9]{6}\b/', $body, $newCode);
        $this->postJson('/api/v1/auth/verification/code', ['email' => $user->email, 'code' => $newCode[0]])->assertOk();
    }

    public function test_existing_signed_verification_links_still_work(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Buyer', 'email' => 'legacy-link@example.test', 'password' => 'strong-password'])->assertCreated();
        $user = User::where('email', 'legacy-link@example.test')->firstOrFail();
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($url)->assertRedirect();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('email_verification_codes', ['user_id' => $user->id]);
    }

    public function test_google_and_unknown_accounts_do_not_receive_password_reset_links(): void
    {
        User::factory()->create(['email' => 'google@example.test', 'google_sub' => 'google-existing', 'password_login_enabled' => false]);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'google@example.test'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.test'])->assertOk();
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_buyer_cannot_access_seller_or_admin_endpoints(): void
    {
        $buyer = User::factory()->create()->refresh();

        $this->actingAs($buyer)->getJson('/api/v1/seller/products')->assertForbidden();
        $this->actingAs($buyer)->getJson('/api/v1/seller/profile')->assertForbidden();
        $this->actingAs($buyer)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_admin_can_browse_public_catalog_but_cannot_checkout_as_buyer(): void
    {
        $this->fixture();
        $admin = User::factory()->create()->refresh();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();
        $variantId = DB::table('variants')->where('sku', 'SAFE')->value('id');

        $this->actingAs($admin)->getJson('/api/v1/categories')->assertOk();
        $this->actingAs($admin)->getJson('/api/v1/products?q=Bowl')->assertOk()->assertJsonFragment(['name' => 'Bowl']);
        $this->actingAs($admin)->getJson('/api/v1/variants/'.$variantId)->assertOk()->assertJsonPath('name', 'Bowl');
        $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->actingAs($admin)->postJson('/api/v1/checkout', [])->assertForbidden();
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
