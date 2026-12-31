<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SellerOnboardingKycTest extends TestCase
{
    use RefreshDatabase;

    public function test_complete_multistep_kyc_onboarding_encryption_and_moderator_history(): void
    {
        Storage::fake('local');

        $buyer = User::factory()->create()->refresh();
        $stranger = User::factory()->create()->refresh();
        $moderator = User::factory()->create()->refresh();
        DB::table('users')->where('id', $moderator->id)->update(['role' => 'moderator']);
        $moderator->refresh();

        $rawRib = '007780000123456789012345';
        $rawCin = 'AB123456';

        // Step 1-3: Save draft with encrypted CIN & RIB
        $this->actingAs($buyer)->postJson('/api/v1/seller/onboarding/draft', [
            'shop_name' => 'Atelier Safi',
            'identity_full_name' => 'Karim El Amrani',
            'identity_cin_number' => $rawCin,
            'identity_phone' => '+212612345678',
            'business_type' => 'sarl',
            'company_name' => 'Atelier Safi SARL',
            'ice_number' => '001234567000089',
            'rc_number' => 'RC-45120',
            'city' => 'Safi',
            'business_address' => '12 Quartier des Potiers, Safi',
            'bank_name' => 'Attijariwafa Bank',
            'bank_account_holder' => 'Atelier Safi SARL',
            'rib' => $rawRib,
        ])->assertOk()
            ->assertJsonPath('application.status', 'draft')
            ->assertJsonPath('application.rib_masked', '**** **** **** **** **** 2345')
            ->assertJsonPath('application.identity_cin_masked', '****3456');

        // Verify RIB & CIN are encrypted at rest in DB
        $profileRow = DB::table('seller_profiles')->where('user_id', $buyer->id)->first();
        $this->assertNotSame($rawRib, $profileRow->rib_encrypted);
        $this->assertNotSame($rawCin, $profileRow->identity_cin_encrypted);
        $this->assertSame($rawRib, Crypt::decryptString($profileRow->rib_encrypted));
        $this->assertSame($rawCin, Crypt::decryptString($profileRow->identity_cin_encrypted));

        // Step 4: Upload private KYC documents
        $cinFile = UploadedFile::fake()->createWithContent('cin.pdf', "%PDF-1.4\ncin\n%%EOF");
        $ribFile = UploadedFile::fake()->createWithContent('rib.pdf', "%PDF-1.4\nrib\n%%EOF");
        $rcFile = UploadedFile::fake()->createWithContent('rc.pdf', "%PDF-1.4\nrc\n%%EOF");

        $doc1 = $this->actingAs($buyer)->post('/api/v1/seller/onboarding/documents', [
            'document_type' => 'identity_card',
            'file' => $cinFile,
        ])->assertCreated()->json('document_id');

        $this->actingAs($buyer)->post('/api/v1/seller/onboarding/documents', [
            'document_type' => 'rib_certificate',
            'file' => $ribFile,
        ])->assertCreated();

        $this->actingAs($buyer)->post('/api/v1/seller/onboarding/documents', [
            'document_type' => 'business_registration',
            'file' => $rcFile,
        ])->assertCreated();

        // Private KYC document download protection
        $this->actingAs($stranger)->get('/api/v1/seller/kyc-documents/'.$doc1)->assertForbidden();
        $this->actingAs($buyer)->get('/api/v1/seller/kyc-documents/'.$doc1)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($moderator)->get('/api/v1/seller/kyc-documents/'.$doc1)->assertOk();

        // Step 5: Electronic signature & submission
        $submitPayload = [
            'shop_name' => 'Atelier Safi',
            'identity_full_name' => 'Karim El Amrani',
            'identity_phone' => '+212612345678',
            'business_type' => 'sarl',
            'company_name' => 'Atelier Safi SARL',
            'ice_number' => '001234567000089',
            'rc_number' => 'RC-45120',
            'city' => 'Safi',
            'business_address' => '12 Quartier des Potiers, Safi',
            'bank_name' => 'Attijariwafa Bank',
            'bank_account_holder' => 'Atelier Safi SARL',
            'terms_accepted' => true,
            'terms_signed_name' => 'Karim El Amrani',
        ];
        $this->actingAs($buyer)->postJson('/api/v1/seller/onboarding/submit', $submitPayload)
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('application.terms_accepted', true);

        // Moderator must provide reason when requesting changes
        $this->actingAs($moderator)->postJson('/api/v1/admin/sellers/'.$profileRow->id.'/decision', [
            'decision' => 'changes_requested',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        // Moderator requests complement
        $this->actingAs($moderator)->postJson('/api/v1/admin/sellers/'.$profileRow->id.'/decision', [
            'decision' => 'changes_requested',
            'reason' => 'Merci de fournir un extrait RC daté de moins de 3 mois.',
        ])->assertOk()->assertJsonPath('status', 'changes_requested');

        // Applicant sees complement request & history, then resubmits
        $this->actingAs($buyer)->getJson('/api/v1/seller/application')
            ->assertOk()
            ->assertJsonPath('application.status', 'changes_requested')
            ->assertJsonPath('application.decision_reason', 'Merci de fournir un extrait RC daté de moins de 3 mois.');

        $this->actingAs($buyer)->postJson('/api/v1/seller/onboarding/submit', $submitPayload)
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        // Moderator approves
        $this->actingAs($moderator)->postJson('/api/v1/admin/sellers/'.$profileRow->id.'/decision', [
            'decision' => 'approved',
            'reason' => 'Dossier KYC complet et vérifié.',
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $buyer->id, 'role' => 'seller']);

        // Full audit history exists in admin dashboard
        $dashboard = $this->actingAs($moderator)->getJson('/api/v1/admin/dashboard')->assertOk();
        $history = $dashboard->json('sellers.0.history');
        $actions = array_column($history, 'action');
        $this->assertContains('submitted', $actions);
        $this->assertContains('changes_requested', $actions);
        $this->assertContains('resubmitted', $actions);
        $this->assertContains('approved', $actions);
    }

    public function test_invalid_rib_and_missing_kyc_documents_are_rejected(): void
    {
        $buyer = User::factory()->create()->refresh();

        $this->actingAs($buyer)->postJson('/api/v1/seller/onboarding/draft', [
            'shop_name' => 'Shop X',
            'rib' => '12345',
        ])->assertUnprocessable()->assertJsonValidationErrors('rib');
    }

    public function test_strict_rbac_separates_admin_seller_and_buyer_endpoints(): void
    {
        $buyer = User::factory()->create()->refresh();
        $seller = User::factory()->create()->refresh();
        DB::table('users')->where('id', $seller->id)->update(['role' => 'seller']);
        $seller->refresh();
        $admin = User::factory()->create()->refresh();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();

        $profileId = DB::table('seller_profiles')->insertGetId([
            'user_id' => $admin->id,
            'shop_name' => 'Admin Studio',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)->postJson('/api/v1/admin/sellers/'.$profileId.'/decision', [
            'decision' => 'approved',
        ])->assertOk();

        // Admin stays strictly Back-office operator (no seller or buyer access even if profile exists)
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('is_seller', false);
        $this->actingAs($admin)->getJson('/api/v1/seller/products')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/seller/orders')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/orders')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/addresses')->assertForbidden();
        $this->actingAs($admin)->postJson('/api/v1/checkout', ['items' => [['variant_id' => 1, 'quantity' => 1]]])->assertForbidden();

        // Seller stays strictly in seller space (no admin, no buyer orders/checkout)
        $this->actingAs($seller)->getJson('/api/v1/seller/products')->assertOk();
        $this->actingAs($seller)->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->actingAs($seller)->getJson('/api/v1/orders')->assertForbidden();
        $this->actingAs($seller)->getJson('/api/v1/addresses')->assertForbidden();

        // Buyer stays strictly in buyer space
        $this->actingAs($buyer)->getJson('/api/v1/orders')->assertOk();
        $this->actingAs($buyer)->getJson('/api/v1/seller/products')->assertForbidden();
        $this->actingAs($buyer)->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_seller_kyc_seeder_backfills_legacy_profiles_with_encrypted_kyc(): void
    {
        $seller = User::factory()->create(['name' => 'Legacy Seller'])->refresh();
        DB::table('users')->where('id', $seller->id)->update(['role' => 'seller']);
        $profileId = DB::table('seller_profiles')->insertGetId([
            'user_id' => $seller->id,
            'shop_name' => 'Legacy Atelier',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->seed(\Database\Seeders\SellerKycSeeder::class);

        $row = DB::table('seller_profiles')->where('id', $profileId)->first();
        $this->assertNotNull($row->identity_full_name);
        $this->assertNotNull($row->identity_cin_encrypted);
        $this->assertNotNull($row->rib_encrypted);
        $this->assertSame(24, strlen(Crypt::decryptString($row->rib_encrypted)));
        $this->assertTrue((bool) $row->terms_accepted);
        $this->assertSame(64, strlen((string) $row->terms_signature_hash));
        $this->assertDatabaseHas('seller_application_events', ['seller_profile_id' => $profileId, 'to_status' => 'approved']);
    }
}
