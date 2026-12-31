<?php

namespace Tests\Support;

use App\Support\KeycloakAccessToken;
use Firebase\JWT\JWT;

/** Real tokens for public routes, which read the login themselves instead of through the middleware. */
trait SignsKeycloakTokens
{
    private ?string $keycloakPem = null;

    /** @return array{Authorization: string} */
    protected function bearerFor(string $subject, array $roles = [], array $claims = []): array
    {
        if ($this->keycloakPem === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $this->keycloakPem);
            // Own file per process, so that test runs side by side do not overwrite each other.
            $path = 'storage/framework/testing/public-'.getmypid().'.pem';
            @mkdir(dirname(base_path($path)), 0777, true);
            file_put_contents(base_path($path), openssl_pkey_get_details($key)['key']);
            config(['services.keycloak.public_key_path' => $path]);
            $this->beforeApplicationDestroyed(fn () => @unlink(base_path($path)));
        }

        return ['Authorization' => 'Bearer '.JWT::encode($claims + [
            'iss' => KeycloakAccessToken::ISSUER,
            'aud' => ['flow'],
            'sub' => $subject,
            'exp' => time() + 600,
            'resource_access' => ['flow' => ['roles' => $roles]],
        ], $this->keycloakPem, 'RS256')];
    }
}
