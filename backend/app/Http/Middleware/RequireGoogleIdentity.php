<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireGoogleIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('testing') && ! $request->user()?->google_sub) {
            return response()->json(['message' => 'Please sign in with Google to continue.'], 401);
        }

        return $next($request);
    }
}
