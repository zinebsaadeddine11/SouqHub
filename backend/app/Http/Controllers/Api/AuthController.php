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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        abort_unless(app()->environment('testing'), 404);
        $data = $request->validate(['name' => 'required|string|max:100', 'email' => 'required|email|max:255|unique:users,email', 'password' => 'required|string|min:8|max:200']);
        $user = User::create($data);

        return response()->json(['user' => $this->serializeUser($user), 'token' => $user->createToken('marketplace')->plainTextToken], 201);
    }

    public function login(Request $request): JsonResponse
    {
        abort_unless(app()->environment('testing'), 404);
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'The provided credentials are incorrect.']);
        }

        return response()->json(['user' => $this->serializeUser($user), 'token' => $user->createToken('marketplace')->plainTextToken]);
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
