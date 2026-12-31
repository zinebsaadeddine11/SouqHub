<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SellerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SellerController extends Controller
{
    public const TERMS_VERSION = '2026-01-v1';

    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate(['shop_name' => 'required|string|min:2|max:120']);
        abort_unless($request->user()->role === 'buyer', 403);
        $id = DB::transaction(function () use ($request, $data): int {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $existing = DB::table('seller_profiles')->where('user_id', $request->user()->id)->lockForUpdate()->first();
            if ($existing && in_array($existing->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['shop_name' => 'Vous avez déjà une demande vendeur.']);
            }
            if ($existing) {
                DB::table('seller_profiles')->where('id', $existing->id)->update([
                    'shop_name' => $data['shop_name'],
                    'status' => 'pending',
                    'updated_at' => now(),
                ]);
                DB::table('seller_application_events')->insert([
                    'seller_profile_id' => $existing->id,
                    'actor_id' => $request->user()->id,
                    'action' => 'resubmitted',
                    'from_status' => $existing->status,
                    'to_status' => 'pending',
                    'comment' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return (int) $existing->id;
            }

            $profileId = DB::table('seller_profiles')->insertGetId([
                'user_id' => $request->user()->id,
                'shop_name' => $data['shop_name'],
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('seller_application_events')->insert([
                'seller_profile_id' => $profileId,
                'actor_id' => $request->user()->id,
                'action' => 'submitted',
                'from_status' => null,
                'to_status' => 'pending',
                'comment' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $profileId;
        });

        return response()->json(['id' => $id, 'status' => 'pending'], 201);
    }

    public function application(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $profile = DB::table('seller_profiles')->where('user_id', $request->user()->id)->first();
        if (! $profile) {
            return response()->json(['application' => null, 'terms_version' => self::TERMS_VERSION]);
        }

        return response()->json([
            'application' => self::serializeApplication($profile),
            'terms_version' => self::TERMS_VERSION,
        ]);
    }

    public function saveDraft(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate([
            'shop_name' => 'required|string|min:2|max:120',
            'identity_full_name' => 'nullable|string|min:2|max:150',
            'identity_cin_number' => 'nullable|string|min:4|max:30',
            'identity_phone' => 'nullable|string|min:6|max:30',
            'business_type' => 'nullable|in:auto_entrepreneur,sarl,sa,individual,cooperative',
            'company_name' => 'nullable|string|max:150',
            'ice_number' => ['nullable', 'string', 'regex:/^\d{15}$/'],
            'rc_number' => 'nullable|string|max:50',
            'city' => 'nullable|string|max:100',
            'business_address' => 'nullable|string|max:1000',
            'bank_name' => 'nullable|string|max:100',
            'bank_account_holder' => 'nullable|string|max:150',
            'rib' => ['nullable', 'string'],
        ]);

        $normalizedRib = null;
        if (! empty($data['rib'])) {
            $normalizedRib = preg_replace('/[\s-]+/', '', (string) $data['rib']);
            if (! preg_match('/^\d{24}$/', (string) $normalizedRib)) {
                throw ValidationException::withMessages(['rib' => 'Le RIB marocain doit contenir exactement 24 chiffres.']);
            }
        }

        $profile = DB::transaction(function () use ($request, $data, $normalizedRib): object {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $existing = DB::table('seller_profiles')->where('user_id', $request->user()->id)->lockForUpdate()->first();
            if ($existing && in_array($existing->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['shop_name' => 'Votre dossier est en cours de validation ou déjà approuvé.']);
            }

            $fields = [
                'shop_name' => $data['shop_name'],
                'identity_full_name' => $data['identity_full_name'] ?? $existing?->identity_full_name,
                'identity_phone' => $data['identity_phone'] ?? $existing?->identity_phone,
                'business_type' => $data['business_type'] ?? $existing?->business_type,
                'company_name' => $data['company_name'] ?? $existing?->company_name,
                'ice_number' => $data['ice_number'] ?? $existing?->ice_number,
                'rc_number' => $data['rc_number'] ?? $existing?->rc_number,
                'city' => $data['city'] ?? $existing?->city,
                'business_address' => $data['business_address'] ?? $existing?->business_address,
                'bank_name' => $data['bank_name'] ?? $existing?->bank_name,
                'bank_account_holder' => $data['bank_account_holder'] ?? $existing?->bank_account_holder,
                'updated_at' => now(),
            ];

            if (! empty($data['identity_cin_number'])) {
                $cin = strtoupper(preg_replace('/\s+/', '', (string) $data['identity_cin_number']));
                $fields['identity_cin_encrypted'] = Crypt::encryptString($cin);
                $fields['identity_cin_last4'] = substr($cin, -4);
            }

            if ($normalizedRib !== null) {
                $fields['rib_encrypted'] = Crypt::encryptString($normalizedRib);
                $fields['rib_last4'] = substr($normalizedRib, -4);
            }

            if ($existing) {
                DB::table('seller_profiles')->where('id', $existing->id)->update($fields);
                $id = (int) $existing->id;
            } else {
                $fields['user_id'] = $request->user()->id;
                $fields['status'] = 'draft';
                $fields['created_at'] = now();
                $id = DB::table('seller_profiles')->insertGetId($fields);
            }

            return DB::table('seller_profiles')->where('id', $id)->first();
        });

        return response()->json(['application' => self::serializeApplication($profile)]);
    }

    public function uploadDocument(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate([
            'document_type' => 'required|in:identity_card,business_registration,rib_certificate,other',
            'file' => 'required|file|max:5120|mimes:pdf,jpg,jpeg,png,webp',
            'shop_name' => 'nullable|string|min:2|max:120',
        ]);

        $profile = DB::table('seller_profiles')->where('user_id', $request->user()->id)->first();
        if (! $profile) {
            $id = DB::table('seller_profiles')->insertGetId([
                'user_id' => $request->user()->id,
                'shop_name' => $data['shop_name'] ?? ($request->user()->name.' Boutique'),
                'status' => 'draft',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $profile = DB::table('seller_profiles')->where('id', $id)->first();
        }
        if (in_array($profile->status, ['pending', 'approved'], true)) {
            throw ValidationException::withMessages(['file' => 'Les pièces ne peuvent plus être modifiées pendant la validation.']);
        }

        $file = $request->file('file');
        $path = $file->store('kyc-documents/'.$profile->id, 'local');
        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'Impossible d’enregistrer le justificatif KYC.']);
        }

        $oldPath = null;
        try {
            $docId = DB::transaction(function () use ($request, $profile, $data, $file, $path, &$oldPath): int {
                if ($data['document_type'] !== 'other') {
                    $existing = DB::table('seller_kyc_documents')
                        ->where('seller_profile_id', $profile->id)
                        ->where('document_type', $data['document_type'])
                        ->first();
                    if ($existing) {
                        $oldPath = $existing->file_path;
                        DB::table('seller_kyc_documents')->where('id', $existing->id)->delete();
                    }
                }

                $docId = DB::table('seller_kyc_documents')->insertGetId([
                    'seller_profile_id' => $profile->id,
                    'document_type' => $data['document_type'],
                    'file_path' => $path,
                    'original_name' => basename(str_replace('\\', '/', $file->getClientOriginalName())),
                    'mime_type' => (string) $file->getMimeType(),
                    'size_bytes' => (int) $file->getSize(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('seller_application_events')->insert([
                    'seller_profile_id' => $profile->id,
                    'actor_id' => $request->user()->id,
                    'action' => 'document_uploaded',
                    'from_status' => $profile->status,
                    'to_status' => $profile->status,
                    'comment' => $data['document_type'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $docId;
            }, 3);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }

        $updated = DB::table('seller_profiles')->where('id', $profile->id)->first();

        return response()->json([
            'document_id' => $docId,
            'application' => self::serializeApplication($updated),
        ], 201);
    }

    public function submitOnboarding(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'buyer', 403);
        $data = $request->validate([
            'shop_name' => 'required|string|min:2|max:120',
            'identity_full_name' => 'required|string|min:2|max:150',
            'identity_cin_number' => 'nullable|string|min:4|max:30',
            'identity_phone' => 'required|string|min:6|max:30',
            'business_type' => 'required|in:auto_entrepreneur,sarl,sa,individual,cooperative',
            'company_name' => 'nullable|string|max:150',
            'ice_number' => ['nullable', 'string', 'regex:/^\d{15}$/'],
            'rc_number' => 'nullable|string|max:50',
            'city' => 'required|string|min:2|max:100',
            'business_address' => 'required|string|min:5|max:1000',
            'bank_name' => 'required|string|min:2|max:100',
            'bank_account_holder' => 'required|string|min:2|max:150',
            'rib' => ['nullable', 'string'],
            'terms_accepted' => 'required|accepted',
            'terms_signed_name' => 'required|string|min:2|max:150',
        ]);

        if ($data['business_type'] !== 'individual' && empty($data['company_name'])) {
            throw ValidationException::withMessages(['company_name' => 'La raison sociale est obligatoire pour une société ou un auto-entrepreneur.']);
        }

        $normalizedRib = null;
        if (! empty($data['rib'])) {
            $normalizedRib = preg_replace('/[\s-]+/', '', (string) $data['rib']);
            if (! preg_match('/^\d{24}$/', (string) $normalizedRib)) {
                throw ValidationException::withMessages(['rib' => 'Le RIB marocain doit contenir exactement 24 chiffres.']);
            }
        }

        $profile = DB::transaction(function () use ($request, $data, $normalizedRib): object {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $existing = DB::table('seller_profiles')->where('user_id', $request->user()->id)->lockForUpdate()->first();
            if ($existing && in_array($existing->status, ['pending', 'approved'], true)) {
                throw ValidationException::withMessages(['shop_name' => 'Vous avez déjà une demande en cours ou validée.']);
            }

            if (empty($data['identity_cin_number']) && empty($existing?->identity_cin_encrypted)) {
                throw ValidationException::withMessages(['identity_cin_number' => 'Le numéro de CIN est requis.']);
            }
            if ($normalizedRib === null && empty($existing?->rib_encrypted)) {
                throw ValidationException::withMessages(['rib' => 'Le RIB (24 chiffres) est requis.']);
            }

            $profileId = $existing?->id;
            if (! $profileId) {
                throw ValidationException::withMessages(['documents' => 'Veuillez téléverser vos justificatifs KYC avant de soumettre.']);
            }

            $docTypes = DB::table('seller_kyc_documents')->where('seller_profile_id', $profileId)->pluck('document_type')->all();
            if (! in_array('identity_card', $docTypes, true) || ! in_array('rib_certificate', $docTypes, true)) {
                throw ValidationException::withMessages(['documents' => 'Les pièces d’identité (CIN) et attestation RIB sont obligatoires.']);
            }

            $signedAt = now();
            $signaturePayload = [
                'user_id' => $request->user()->id,
                'shop_name' => $data['shop_name'],
                'terms_version' => self::TERMS_VERSION,
                'signed_name' => $data['terms_signed_name'],
                'signed_at' => $signedAt->toIso8601String(),
                'ip' => (string) $request->ip(),
            ];
            $signatureHash = hash('sha256', json_encode($signaturePayload, JSON_THROW_ON_ERROR));

            $fields = [
                'shop_name' => $data['shop_name'],
                'status' => 'pending',
                'decision_reason' => null,
                'identity_full_name' => $data['identity_full_name'],
                'identity_phone' => $data['identity_phone'],
                'business_type' => $data['business_type'],
                'company_name' => $data['company_name'] ?? null,
                'ice_number' => $data['ice_number'] ?? null,
                'rc_number' => $data['rc_number'] ?? null,
                'city' => $data['city'],
                'business_address' => $data['business_address'],
                'bank_name' => $data['bank_name'],
                'bank_account_holder' => $data['bank_account_holder'],
                'terms_accepted' => true,
                'terms_version' => self::TERMS_VERSION,
                'terms_signed_name' => $data['terms_signed_name'],
                'terms_signed_at' => $signedAt,
                'terms_signature_hash' => $signatureHash,
                'terms_signed_ip' => (string) $request->ip(),
                'updated_at' => $signedAt,
            ];

            if (! empty($data['identity_cin_number'])) {
                $cin = strtoupper(preg_replace('/\s+/', '', (string) $data['identity_cin_number']));
                $fields['identity_cin_encrypted'] = Crypt::encryptString($cin);
                $fields['identity_cin_last4'] = substr($cin, -4);
            }

            if ($normalizedRib !== null) {
                $fields['rib_encrypted'] = Crypt::encryptString($normalizedRib);
                $fields['rib_last4'] = substr($normalizedRib, -4);
            }

            $fromStatus = $existing->status;
            DB::table('seller_profiles')->where('id', $profileId)->update($fields);

            DB::table('seller_application_events')->insert([
                'seller_profile_id' => $profileId,
                'actor_id' => $request->user()->id,
                'action' => $fromStatus === 'changes_requested' ? 'resubmitted' : 'submitted',
                'from_status' => $fromStatus,
                'to_status' => 'pending',
                'comment' => 'Dossier envoyé et signé électroniquement',
                'created_at' => $signedAt,
                'updated_at' => $signedAt,
            ]);

            return DB::table('seller_profiles')->where('id', $profileId)->first();
        }, 3);

        return response()->json([
            'id' => $profile->id,
            'status' => $profile->status,
            'application' => self::serializeApplication($profile),
        ]);
    }

    public function downloadKycDocument(Request $request, int $docId): BinaryFileResponse
    {
        $doc = DB::table('seller_kyc_documents')
            ->join('seller_profiles', 'seller_kyc_documents.seller_profile_id', '=', 'seller_profiles.id')
            ->where('seller_kyc_documents.id', $docId)
            ->select('seller_kyc_documents.*', 'seller_profiles.user_id')
            ->first();
        abort_unless($doc, 404);

        $user = $request->user();
        abort_unless((int) $doc->user_id === (int) $user->id || in_array($user->role, ['moderator', 'admin'], true), 403);
        abort_unless(Storage::disk('local')->exists($doc->file_path), 404);

        return response()->download(
            Storage::disk('local')->path($doc->file_path),
            $doc->original_name,
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']
        );
    }

    /** @return array<string,mixed> */
    public static function serializeApplication(object $profile): array
    {
        $documents = DB::table('seller_kyc_documents')
            ->where('seller_profile_id', $profile->id)
            ->orderBy('id')
            ->select('id', 'document_type', 'original_name', 'mime_type', 'size_bytes', 'created_at')
            ->get();

        $history = DB::table('seller_application_events')
            ->leftJoin('users', 'seller_application_events.actor_id', '=', 'users.id')
            ->where('seller_application_events.seller_profile_id', $profile->id)
            ->orderBy('seller_application_events.id')
            ->select(
                'seller_application_events.id',
                'seller_application_events.action',
                'seller_application_events.from_status',
                'seller_application_events.to_status',
                'seller_application_events.comment',
                'seller_application_events.created_at',
                'users.name as actor_name'
            )
            ->get();

        return [
            'id' => (int) $profile->id,
            'user_id' => (int) $profile->user_id,
            'shop_name' => $profile->shop_name,
            'status' => $profile->status,
            'decision_reason' => $profile->decision_reason,
            'identity_full_name' => $profile->identity_full_name,
            'identity_cin_masked' => $profile->identity_cin_last4 ? '****'.$profile->identity_cin_last4 : null,
            'identity_phone' => $profile->identity_phone,
            'business_type' => $profile->business_type,
            'company_name' => $profile->company_name,
            'ice_number' => $profile->ice_number,
            'rc_number' => $profile->rc_number,
            'city' => $profile->city,
            'business_address' => $profile->business_address,
            'bank_name' => $profile->bank_name,
            'bank_account_holder' => $profile->bank_account_holder,
            'rib_masked' => $profile->rib_last4 ? '**** **** **** **** **** '.$profile->rib_last4 : null,
            'rib_encrypted_present' => ! empty($profile->rib_encrypted),
            'terms_accepted' => (bool) $profile->terms_accepted,
            'terms_version' => $profile->terms_version,
            'terms_signed_name' => $profile->terms_signed_name,
            'terms_signed_at' => $profile->terms_signed_at,
            'terms_signature_hash' => $profile->terms_signature_hash,
            'documents' => $documents,
            'history' => $history,
            'created_at' => $profile->created_at,
            'updated_at' => $profile->updated_at,
        ];
    }

    public function profile(Request $request): JsonResponse
    {
        abort_unless(SellerAccess::canManageTeam($request->user()), 403);
        $profile = DB::table('seller_profiles')->where('user_id', $request->user()->id)->first();
        abort_unless($profile, 404);

        return response()->json(['shop_name' => $profile->shop_name, 'return_address' => $profile->return_address]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        abort_unless(SellerAccess::canManageTeam($request->user()), 403);
        $data = $request->validate(['return_address' => 'required|string|min:5|max:1000']);
        DB::table('seller_profiles')->where('user_id', $request->user()->id)->update(['return_address' => $data['return_address'], 'updated_at' => now()]);

        return response()->json(['status' => 'updated']);
    }

    public function collaborators(Request $request): JsonResponse
    {
        abort_unless(SellerAccess::canManageTeam($request->user()), 403);
        $rows = DB::table('shop_collaborators')
            ->leftJoin('users', 'shop_collaborators.user_id', '=', 'users.id')
            ->where('shop_collaborators.seller_id', $request->user()->id)
            ->orderByDesc('shop_collaborators.id')
            ->select(
                'shop_collaborators.id',
                'shop_collaborators.user_email',
                'shop_collaborators.permission',
                'shop_collaborators.user_id',
                'users.name as user_name',
                'shop_collaborators.created_at'
            )
            ->get();

        return response()->json($rows);
    }

    public function addCollaborator(Request $request): JsonResponse
    {
        abort_unless(SellerAccess::canManageTeam($request->user()), 403);
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'permission' => 'required|in:catalog,orders',
        ]);
        $email = strtolower(trim($data['email']));
        if ($email === strtolower(trim((string) $request->user()->email))) {
            throw ValidationException::withMessages(['email' => 'Vous êtes déjà propriétaire de cette boutique.']);
        }

        $row = DB::transaction(function () use ($request, $email, $data): object {
            if (DB::table('shop_collaborators')->where('seller_id', $request->user()->id)->where('user_email', $email)->exists()) {
                throw ValidationException::withMessages(['email' => 'Ce collaborateur appartient déjà à votre équipe.']);
            }
            $existingUser = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
            $userId = null;
            if ($existingUser) {
                if (! in_array($existingUser->role, ['buyer', 'collaborator'], true)) {
                    throw ValidationException::withMessages(['email' => 'Ce compte possède déjà un rôle vendeur ou opérateur incompatible.']);
                }
                if (DB::table('shop_collaborators')->where('user_id', $existingUser->id)->where('seller_id', '!=', $request->user()->id)->exists()) {
                    throw ValidationException::withMessages(['email' => 'Ce collaborateur est déjà rattaché à une autre boutique.']);
                }
                $userId = (int) $existingUser->id;
                DB::table('users')->where('id', $userId)->update(['role' => 'collaborator', 'updated_at' => now()]);
            }

            $id = DB::table('shop_collaborators')->insertGetId([
                'seller_id' => $request->user()->id,
                'user_id' => $userId,
                'user_email' => $email,
                'permission' => $data['permission'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('shop_collaborators')->where('id', $id)->first();
        }, 3);

        return response()->json($row, 201);
    }

    public function removeCollaborator(Request $request, int $id): JsonResponse
    {
        abort_unless(SellerAccess::canManageTeam($request->user()), 403);
        DB::transaction(function () use ($request, $id): void {
            $row = DB::table('shop_collaborators')->where('id', $id)->where('seller_id', $request->user()->id)->lockForUpdate()->first();
            abort_unless($row, 404);
            DB::table('shop_collaborators')->where('id', $id)->delete();
            if ($row->user_id) {
                $stillCollaborator = DB::table('shop_collaborators')->where('user_id', $row->user_id)->exists();
                if (! $stillCollaborator) {
                    DB::table('users')->where('id', $row->user_id)->where('role', 'collaborator')->update(['role' => 'buyer', 'updated_at' => now()]);
                }
            }
        }, 3);

        return response()->json(['status' => 'removed']);
    }

    public function orders(Request $request): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageOrders($request->user()), 403);
        $orders = DB::table('sub_orders')->where('seller_id', $shopId)->orderByDesc('id')->get();
        foreach ($orders as $order) {
            $order->disputes = DB::table('disputes')->where('sub_order_id', $order->id)->get();
            $order->lines = DB::table('order_lines')->where('sub_order_id', $order->id)->get();
            foreach ($order->lines as $line) {
                $line->returns = DB::table('returns')->where('order_line_id', $line->id)->get();
            }
        }

        return response()->json($orders);
    }

    public function advance(Request $request, int $id): JsonResponse
    {
        $shopId = SellerAccess::shopOwnerId($request->user());
        abort_unless($shopId !== null && SellerAccess::canManageOrders($request->user()), 403);
        $data = $request->validate(['status' => 'required|in:accepted,preparing']);
        $from = $data['status'] === 'accepted' ? 'confirmed' : 'accepted';
        $changed = DB::table('sub_orders')->where('id', $id)->where('seller_id', $shopId)->where('status', $from)->update(['status' => $data['status'], 'updated_at' => now()]);
        if (! $changed) {
            throw ValidationException::withMessages(['status' => 'Invalid order transition.']);
        }

        return response()->json(['status' => $data['status']]);
    }
}
