<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireGoogleIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! app()->environment('testing') && ! $user?->google_sub && ! ($user?->password_login_enabled && $user?->email_verified_at && in_array($user?->role, ['buyer', 'seller'], true))) {
            return response()->json(['message' => 'Please sign in with Google to continue.'], 401);
        }

        return $next($request);
    }
}
