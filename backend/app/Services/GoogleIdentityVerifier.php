<?php

namespace App\Services;

use Google\Auth\AccessToken;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class GoogleIdentityVerifier
{
    public function __construct(private ?AccessToken $accessToken = null) {}

    /** @return array{sub:string,email:string,name?:string,email_verified:bool} */
    public function verify(string $credential): array
    {
        $clientId = (string) config('services.google.client_id');
        if ($clientId === '') {
            abort(503, 'La connexion Google n’est pas configurée.');
        }
        try {
            $claims = ($this->accessToken ?? new AccessToken)->verify($credential, ['audience' => $clientId]);
        } catch (Throwable $exception) {
            Log::warning('Google token verification service unavailable', ['exception_type' => $exception::class]);
            abort(503, 'Impossible de vérifier la connexion Google pour le moment. Réessaie dans quelques instants.');
        }
        if (! is_array($claims) || empty($claims['sub']) || empty($claims['email'])) {
            throw ValidationException::withMessages(['credential' => 'La connexion Google est invalide ou a expiré. Réessaie.']);
        }
        if (($claims['email_verified'] ?? false) !== true) {
            throw ValidationException::withMessages(['credential' => 'Cette adresse e-mail Google n’est pas vérifiée.']);
        }

        return $claims;
    }
}
