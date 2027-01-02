<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GoogleIdentityVerifier;
use App\Support\SellerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\RedirectResponse;

class AuthController extends Controller
{
    public function googleConfig(): JsonResponse
    {
        return response()->json(['client_id' => config('services.google.client_id') ?: null]);
    }

    public function google(Request $request, GoogleIdentityVerifier $verifier): JsonResponse
    {
        $data = $request->validate(['credential' => 'required|string|max:10000']);
        $identity = $verifier->verify($data['credential']);
        $user = User::where('google_sub', $identity['sub'])->first();
        if (! $user) {
            if (User::where('email', $identity['email'])->exists()) {
                return response()->json(['message' => 'This email belongs to an existing account. Contact the administrator to link it securely.'], 409);
            }
            $email = strtolower(trim($identity['email']));
            $invite = DB::table('shop_collaborators')->where('user_email', $email)->first();
            $user = new User;
            $user->forceFill([
                'name' => $identity['name'] ?? $identity['email'],
                'email' => $identity['email'],
                'google_sub' => $identity['sub'],
                'password' => Str::random(64),
                'role' => $invite ? 'collaborator' : 'buyer',
            ])->save();
            if ($invite) {
                DB::table('shop_collaborators')->where('id', $invite->id)->update(['user_id' => $user->id, 'updated_at' => now()]);
            }
        }

        return response()->json(['user' => $this->serializeUser($user), 'token' => $user->createToken('google')->plainTextToken]);
    }

    public function register(Request $request): JsonResponse
    {
        $this->ensureMailAvailable();
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['name' => 'required|string|max:100', 'email' => 'required|email|max:255|unique:users,email', 'password' => 'required|string|min:8|max:72']);
        $user = new User($data);
        $user->forceFill(['password_login_enabled' => true])->save();

        $this->sendVerification($user);

        return response()->json(['message' => 'Please verify your email address.', 'delivery' => $this->mailDelivery()], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string|max:72']);
        $user = User::where('email', $data['email'])->where('password_login_enabled', true)->whereNull('google_sub')->whereNotIn('role', ['admin', 'moderator', 'finance', 'collaborator'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'The provided credentials are incorrect.']);
        }

        if (! $user->email_verified_at) {
            return response()->json(['message' => 'Please verify your email address.', 'code' => 'email_unverified'], 403);
        }

        return response()->json(['user' => $this->serializeUser($user), 'token' => $user->createToken('marketplace')->plainTextToken]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $this->ensureMailAvailable();
        $data = $request->validate(['email' => 'required|email|max:255']);
        $user = User::where('email', strtolower(trim($data['email'])))->where('password_login_enabled', true)->whereNull('google_sub')->whereNull('email_verified_at')->first();
        if ($user) {
            $this->sendVerification($user);
        }

        return response()->json(['message' => 'If eligible, a verification email has been sent.', 'delivery' => $this->mailDelivery()]);
    }

    public function verifyEmail(Request $request, int $id, string $hash): RedirectResponse
    {
        $user = User::whereKey($id)->where('password_login_enabled', true)->whereNull('google_sub')->firstOrFail();
        abort_unless(hash_equals(sha1($user->email), $hash), 403);
        if (! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
        DB::table('email_verification_codes')->where('user_id', $user->id)->delete();

        return redirect()->away(rtrim(config('app.frontend_url'), '/').'/login?verified=1');
    }

    public function verifyCode(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email|max:255', 'code' => ['required', 'string', 'regex:/^[0-9]{6}$/']]);
        $email = strtolower(trim($data['email']));
        $verified = DB::transaction(function () use ($email, $data): bool {
            $user = User::where('email', $email)->where('password_login_enabled', true)->whereNull('google_sub')->whereNull('email_verified_at')->lockForUpdate()->first();
            if (! $user) {
                return false;
            }
            $record = DB::table('email_verification_codes')->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $record || $record->attempts >= 5 || now()->greaterThanOrEqualTo($record->expires_at)) {
                return false;
            }
            if (! Hash::check($data['code'], $record->code_hash)) {
                DB::table('email_verification_codes')->where('user_id', $user->id)->increment('attempts');
                return false;
            }
            $user->forceFill(['email_verified_at' => now()])->save();
            DB::table('email_verification_codes')->where('user_id', $user->id)->delete();

            return true;
        });

        if (! $verified) {
            throw ValidationException::withMessages(['code' => 'Code invalide ou expiré. Demandez un nouveau code et réessayez.']);
        }

        return response()->json(['message' => 'Email verified.']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $this->ensureMailAvailable();
        $data = $request->validate(['email' => 'required|email|max:255']);
        $user = User::where('email', strtolower(trim($data['email'])))->where('password_login_enabled', true)->whereNull('google_sub')->whereNotNull('email_verified_at')->whereIn('role', ['buyer', 'seller'])->first();
        if ($user) {
            $token = Password::broker()->createToken($user);
            $url = rtrim(config('app.frontend_url'), '/').'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]);
            Mail::raw("Pour choisir un nouveau mot de passe SouqHub, ouvre ce lien valable 60 minutes :\n\n{$url}\n\nSi tu n'as rien demandé, ignore cet e-mail.", fn ($message) => $message->to($user->email)->subject('Réinitialiser votre mot de passe SouqHub'));
        }

        return response()->json(['message' => 'If eligible, a reset email has been sent.', 'delivery' => $this->mailDelivery()]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => 'required|email|max:255', 'token' => 'required|string', 'password' => 'required|string|min:8|max:72|confirmed']);
        $user = User::where('email', $data['email'])->where('password_login_enabled', true)->whereNull('google_sub')->whereNotNull('email_verified_at')->whereIn('role', ['buyer', 'seller'])->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        }
        $status = Password::broker()->reset($data, function (User $account, string $password): void {
            $account->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $account->tokens()->delete();
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        }

        return response()->json(['message' => 'Password reset.']);
    }

    private function sendVerification(User $user): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $canSend = DB::transaction(function () use ($user, $code): bool {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = DB::table('email_verification_codes')->where('user_id', $user->id)->lockForUpdate()->first();
            $attempts = $existing && now()->lessThan($existing->expires_at) ? $existing->attempts : 0;
            if ($attempts >= 5) {
                return false;
            }
            DB::table('email_verification_codes')->updateOrInsert(['user_id' => $user->id], [
                'code_hash' => Hash::make($code),
                'attempts' => $attempts,
                'expires_at' => $attempts > 0 ? $existing->expires_at : now()->addMinutes(10),
                'updated_at' => now(),
                'created_at' => $existing?->created_at ?? now(),
            ]);
            return true;
        });
        if (! $canSend) {
            return;
        }
        Mail::raw("Votre code de confirmation SouqHub est : {$code}\n\nIl est valable jusqu'à 10 minutes. Ne partagez ce code avec personne.\n\nSi vous n'avez pas créé de compte, ignorez cet e-mail.", fn ($message) => $message->to($user->email)->subject('Votre code de confirmation SouqHub'));
    }

    private function mailDelivery(): string
    {
        return app()->environment('local') && config('mail.default') === 'log' ? 'local_log' : 'email';
    }

    private function ensureMailAvailable(): void
    {
        abort_if(app()->environment('production') && in_array(config('mail.default'), ['log', 'array'], true), 503, 'Email delivery is not configured.');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->serializeUser($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    /** @return array<string,mixed> */
    private function serializeUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'is_seller' => $user->role === 'seller',
            'seller_permission' => SellerAccess::permission($user),
        ];
    }
}
