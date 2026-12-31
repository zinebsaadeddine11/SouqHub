<?php

namespace Tests\Unit;

use App\Services\GoogleIdentityVerifier;
use Firebase\JWT\JWT;
use Google\Auth\AccessToken;
use GuzzleHttp\Psr7\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleIdentityVerifierTest extends TestCase
{
    use RefreshDatabase;
    public function test_signed_token_is_verified_and_wrong_audience_and_expiry_are_rejected(): void
    {
        config(['services.google.client_id' => 'local-test-client']);
        $config = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        if (is_file($config)) { $options['config'] = $config; }
        $key = openssl_pkey_new($options);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $privateKey, null, is_file($config) ? ['config' => $config] : []));
        $public = openssl_pkey_get_details($key);
        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'test-key', 'alg' => 'RS256', 'n' => JWT::urlsafeB64Encode($public['rsa']['n']), 'e' => JWT::urlsafeB64Encode($public['rsa']['e'])]]];
        $handler = fn () => new Response(200, ['Content-Type' => 'application/json'], json_encode($jwks, JSON_THROW_ON_ERROR));
        $verifier = new GoogleIdentityVerifier(new AccessToken($handler));
        $claims = ['iss' => 'https://accounts.google.com', 'aud' => 'local-test-client', 'sub' => 'test-subject', 'email' => 'test@example.test', 'email_verified' => true, 'iat' => time() - 10, 'exp' => time() + 300];
        $valid = JWT::encode($claims, $privateKey, 'RS256', 'test-key');
        $this->assertSame('test-subject', $verifier->verify($valid)['sub']);
        $this->app->instance(GoogleIdentityVerifier::class, $verifier);
        $this->postJson('/api/v1/auth/google', ['credential' => $valid])->assertOk()->assertJsonPath('user.email', 'test@example.test')->assertJsonStructure(['token']);
        $otherKey = openssl_pkey_new($options);
        $this->assertNotFalse($otherKey);
        $this->assertTrue(openssl_pkey_export($otherKey, $otherPrivate, null, is_file($config) ? ['config' => $config] : []));
        $forged = JWT::encode($claims, $otherPrivate, 'RS256', 'test-key');
        try { $verifier->verify($forged); $this->fail('Expected signature rejection.'); } catch (ValidationException) { $this->assertTrue(true); }
        foreach ([['aud' => 'other-client'], ['exp' => time() - 30], ['email_verified' => false]] as $changes) {
            $invalid = JWT::encode(array_replace($claims, $changes), $privateKey, 'RS256', 'test-key');
            try { $verifier->verify($invalid); $this->fail('Expected invalid token rejection.'); }
            catch (ValidationException) { $this->assertTrue(true); }
        }
    }
}
