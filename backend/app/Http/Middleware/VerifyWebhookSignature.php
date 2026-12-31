<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next, string $source): Response
    {
        abort_unless(in_array($source, ['payment', 'carrier'], true), 404);
        $secret = (string) config('services.souqhub.'.$source.'_secret');
        $signature = (string) $request->header('X-SouqHub-Signature');
        if ($secret === '' || ! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            abort(401, 'Invalid webhook signature.');
        }

        return $next($request);
    }
}
