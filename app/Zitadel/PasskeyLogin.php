<?php

namespace App\Zitadel;

use App\Instances\LoginServiceClients;
use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdTokenVerifier;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderFactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Neue Anmeldung mit Passkey beim eigenen Anmeldedienst (#183; KONZEPT-IDENT VS4, VS5, KONZEPT-ANMELDUNG §3d PP8), nur um
 * eine Person für einen einzelnen Schritt zu belegen. Es entsteht keine Sitzung in Ident, und nichts aus dem Token bleibt.
 *
 * Eigene Anwendung ohne Geheimnis (Authorization Code mit PKCE), eingetragen als Anwendung des Anmeldedienstes
 * (`ident:login-client`): Sie erhält nie Organisationen oder Rollen. Einmalwerte der Anmeldung folgen aus dem Geheimnis im
 * Browser und dem Zustand; gespeichert ist keiner davon.
 */
final class PasskeyLogin
{
    public function configured(): bool
    {
        return is_string(config('ident.module_roles.client_id')) && LoginServiceClients::has((string) config('ident.module_roles.client_id'));
    }

    public function url(#[\SensitiveParameter] string $state, #[\SensitiveParameter] string $browser, string $redirectUri): string
    {
        $provider = $this->provider();
        $endpoint = Discovery::metadata($provider)->authorizationEndpoint;

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query(['response_type' => 'code', 'client_id' => $provider->clientId,
            'redirect_uri' => $redirectUri, 'scope' => 'openid', 'state' => $state, 'nonce' => self::derive('nonce', $state, $browser),
            'code_challenge' => AuthorizationRequest::challenge(self::derive('verifier', $state, $browser)), 'code_challenge_method' => 'S256',
            ...AuthorizationRequest::STEP_UP_PARAMETERS], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Kennung der Person, die sich seit `$since` mit Passkey neu angemeldet hat.
     *
     * @throws FederationFailed bei jedem Zweifel; `factor_missing` ohne Beleg des Passkeys oder der neuen Anmeldung
     */
    public function subject(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $state, #[\SensitiveParameter] string $browser, string $redirectUri, int $since): string
    {
        $provider = $this->provider();
        try {
            $response = Http::asForm()->acceptJson()->timeout(Discovery::TIMEOUT)->connectTimeout(Discovery::TIMEOUT)->withoutRedirecting()
                ->post(Discovery::metadata($provider)->tokenEndpoint, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri,
                    'client_id' => $provider->clientId, 'code_verifier' => self::derive('verifier', $state, $browser)]);
        } catch (ConnectionException) {
            throw FederationFailed::because('token_failed');
        }
        $token = $response->successful() && strlen($response->body()) <= Discovery::MAX_BYTES ? $response->json('id_token') : null;
        if (! is_string($token) || $token === '') {
            throw FederationFailed::because('token_failed');
        }
        [$identity, , $claims] = IdTokenVerifier::verifyWithClaims($provider, $token, self::derive('nonce', $state, $browser), null, $since);
        if (! $identity->freshFactor || ! ProviderFactor::passkey($provider, $claims)) {
            throw FederationFailed::because('factor_missing');
        }

        return $identity->subject;
    }

    public static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function derive(string $use, #[\SensitiveParameter] string $state, #[\SensitiveParameter] string $browser): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', "module-role|{$use}|{$state}", $browser, true)), '+/', '-_'), '=');
    }

    private function provider(): Provider
    {
        if (! $this->configured()) {
            throw FederationFailed::because('not_configured');
        }

        return Provider::fromArray('modulrollen', ['kind' => 'ident', 'issuer' => (string) config('ident.issuer'), 'client_id' => (string) config('ident.module_roles.client_id'), 'second_factor' => true]);
    }
}
