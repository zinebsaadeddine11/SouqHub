<?php

namespace Database\Seeders;

use App\Http\Controllers\Api\SellerController;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class SellerKycSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Demo KYC seeder is disabled in production.');
        }

        $presets = [
            'Atelier Sanaa' => [
                'full_name' => 'Vendeur Exemple 1',
                'cin' => 'TEST0001',
                'phone' => '+212600000001',
                'business_type' => 'auto_entrepreneur',
                'company_name' => 'Entreprise Exemple 1',
                'ice_number' => '000000000000001',
                'rc_number' => 'RC-TEST-0001',
                'city' => 'Marrakech',
                'business_address' => 'Adresse fictive 1',
                'bank_name' => 'Banque fictive',
                'rib' => '000000000000000000000001',
            ],
            'Maison Zina' => [
                'full_name' => 'Vendeur Exemple 2',
                'cin' => 'TEST0002',
                'phone' => '+212600000002',
                'business_type' => 'sarl',
                'company_name' => 'Entreprise Exemple 2',
                'ice_number' => '000000000000002',
                'rc_number' => 'RC-TEST-0002',
                'city' => 'Fès',
                'business_address' => 'Adresse fictive 2',
                'bank_name' => 'Banque fictive',
                'rib' => '000000000000000000000002',
            ],
            'Botanica Atlas' => [
                'full_name' => 'Vendeur Exemple 3',
                'cin' => 'TEST0003',
                'phone' => '+212600000003',
                'business_type' => 'cooperative',
                'company_name' => 'Entreprise Exemple 3',
                'ice_number' => '000000000000003',
                'rc_number' => 'RC-TEST-0003',
                'city' => 'Agadir',
                'business_address' => 'Adresse fictive 3',
                'bank_name' => 'Banque fictive',
                'rib' => '000000000000000000000003',
            ],
            'Amjad Creation' => [
                'full_name' => 'Vendeur Exemple 4',
                'cin' => 'TEST0004',
                'phone' => '+212600000004',
                'business_type' => 'sarl',
                'company_name' => 'Entreprise Exemple 4',
                'ice_number' => '000000000000004',
                'rc_number' => 'RC-TEST-0004',
                'city' => 'Casablanca',
                'business_address' => 'Adresse fictive 4',
                'bank_name' => 'Banque fictive',
                'rib' => '000000000000000000000004',
            ],
        ];

        $profiles = DB::table('seller_profiles')->orderBy('id')->get();
        $moderatorId = DB::table('users')->whereIn('role', ['admin', 'moderator'])->orderBy('id')->value('id');

        foreach ($profiles as $profile) {
            $user = DB::table('users')->where('id', $profile->user_id)->first();
            $preset = $presets[$profile->shop_name] ?? null;
            $suffix = str_pad((string) $profile->id, 4, '0', STR_PAD_LEFT);

            // Differentiate duplicate shop names for rejected/buyer test dossiers if needed
            $isBuyerApplicant = $user && $user->role === 'buyer';
            $fullName = $profile->identity_full_name ?: ($isBuyerApplicant ? 'Vendeur Exemple' : ($preset['full_name'] ?? ($user?->name ?: 'Créateur SouqHub')));
            $cin = $isBuyerApplicant ? ('AB19'.$suffix) : ($preset['cin'] ?? ('MA40'.$suffix));
            $phone = $profile->identity_phone ?: ($isBuyerApplicant ? '+21266010'.$suffix : ($preset['phone'] ?? '+21266500'.$suffix));
            $businessType = $profile->business_type ?: ($preset['business_type'] ?? 'auto_entrepreneur');
            $companyName = $profile->company_name ?: ($isBuyerApplicant ? 'Atelier Test Candidature' : ($preset['company_name'] ?? $profile->shop_name));
            $ice = $profile->ice_number ?: ($isBuyerApplicant ? ('00180000000'.$suffix) : ($preset['ice_number'] ?? ('00290000000'.$suffix)));
            $rc = $profile->rc_number ?: ($isBuyerApplicant ? ('RC-RAB-1'.$suffix) : ($preset['rc_number'] ?? ('RC-MAR-2'.$suffix)));
            $city = $profile->city ?: ($isBuyerApplicant ? 'Rabat' : ($preset['city'] ?? 'Casablanca'));
            $businessAddress = $profile->business_address ?: ($isBuyerApplicant ? 'Adresse fictive, Rabat' : ($preset['business_address'] ?? '10 Rue Principale, '.$city));
            $bankName = $profile->bank_name ?: ($preset['bank_name'] ?? 'Banque fictive');
            $bankHolder = $profile->bank_account_holder ?: $companyName;
            $rib = $isBuyerApplicant ? ('10181000000000000001'.$suffix) : ($preset['rib'] ?? ('10178000000000000002'.$suffix));

            $signedAt = $profile->terms_signed_at ?: ($profile->created_at ?: now());
            $signedAtIso = is_string($signedAt) ? date('c', strtotime($signedAt)) : $signedAt->toIso8601String();
            $termsVersion = $profile->terms_version ?: SellerController::TERMS_VERSION;
            $signedName = $profile->terms_signed_name ?: $fullName;
            $signatureHash = $profile->terms_signature_hash ?: hash('sha256', json_encode([
                'user_id' => (int) $profile->user_id,
                'shop_name' => $profile->shop_name,
                'terms_version' => $termsVersion,
                'signed_name' => $signedName,
                'signed_at' => $signedAtIso,
                'ip' => '127.0.0.1',
            ], JSON_THROW_ON_ERROR));

            $updates = [
                'identity_full_name' => $fullName,
                'identity_phone' => $phone,
                'business_type' => $businessType,
                'company_name' => $companyName,
                'ice_number' => $ice,
                'rc_number' => $rc,
                'city' => $city,
                'business_address' => $businessAddress,
                'return_address' => $profile->return_address ?: ($profile->shop_name."\n".$businessAddress."\n".$city),
                'bank_name' => $bankName,
                'bank_account_holder' => $bankHolder,
                'terms_accepted' => true,
                'terms_version' => $termsVersion,
                'terms_signed_name' => $signedName,
                'terms_signed_at' => $signedAt,
                'terms_signature_hash' => $signatureHash,
                'terms_signed_ip' => $profile->terms_signed_ip ?: '127.0.0.1',
                'updated_at' => now(),
            ];

            if (empty($profile->identity_cin_encrypted)) {
                $updates['identity_cin_encrypted'] = Crypt::encryptString($cin);
                $updates['identity_cin_last4'] = substr($cin, -4);
            }

            if (empty($profile->rib_encrypted)) {
                $updates['rib_encrypted'] = Crypt::encryptString($rib);
                $updates['rib_last4'] = substr($rib, -4);
            }

            DB::table('seller_profiles')->where('id', $profile->id)->update($updates);

            if (! DB::table('seller_application_events')->where('seller_profile_id', $profile->id)->exists()) {
                DB::table('seller_application_events')->insert([
                    'seller_profile_id' => $profile->id,
                    'actor_id' => $profile->user_id,
                    'action' => 'submitted',
                    'from_status' => 'draft',
                    'to_status' => 'pending',
                    'comment' => 'Dossier envoyé et signé électroniquement',
                    'created_at' => $profile->created_at ?: now(),
                    'updated_at' => $profile->created_at ?: now(),
                ]);

                if (in_array($profile->status, ['approved', 'rejected', 'changes_requested'], true)) {
                    DB::table('seller_application_events')->insert([
                        'seller_profile_id' => $profile->id,
                        'actor_id' => $moderatorId ?: $profile->user_id,
                        'action' => $profile->status,
                        'from_status' => 'pending',
                        'to_status' => $profile->status,
                        'comment' => $profile->decision_reason ?: ($profile->status === 'approved' ? 'Vendeur validé et approuvé.' : 'Décision enregistrée.'),
                        'created_at' => $profile->updated_at ?: now(),
                        'updated_at' => $profile->updated_at ?: now(),
                    ]);
                }
            }
        }
    }
}
