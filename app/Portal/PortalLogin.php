<?php

namespace App\Portal;

use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdTokenVerifier;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderFactor;
use EduKSX\Core\Federation\TokenClient;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Anmeldung am Portal über den Anbieter der Anmeldung (#150, VS4, VS5), gebaut aus den Bausteinen des Core: Authorization
 * Code mit PKCE, `state`, `nonce`, geprüftes ID-Token. Der fertige Ablauf des Core (`Federation::complete`) passt nicht:
 * Er verlangt ein lokales Konto mit Verknüpfung und gibt den Passkey-Beleg nicht heraus. Darum hier nur das Nötige, mit
 * denselben Prüfungen wie `FederationController::callback()`.
 */
final class PortalLogin
{
    public const PROVIDER = 'portal';

    public static function configured(): bool
    {
        return (string) config('ident.portal.client_id') !== '' && str_starts_with((string) config('ident.issuer'), 'https://');
    }

    /** @param  bool  $profile  Name und Adresse anfordern (nur für die Annahme einer Einladung, EL4 bis EL6) */
    public static function provider(bool $profile = false): Provider
    {
        if (! self::configured()) {
            throw FederationFailed::because('not_configured');
        }

        return Provider::fromArray(self::PROVIDER, ['kind' => 'ident', 'issuer' => (string) config('ident.issuer'), 'client_id' => (string) config('ident.portal.client_id'),
            'second_factor' => true, 'scopes' => $profile ? ['openid', 'profile', 'email'] : ['openid']]);
    }

    /** Adresse beim Anbieter. `$confirm`: frische Bestätigung für ändernde Schritte, sonst Anmeldung. */
    public function start(Request $request, bool $confirm = false, bool $fresh = false, bool $profile = false): string
    {
        $provider = self::provider($profile);

        return AuthorizationRequest::start($request, $provider, Discovery::metadata($provider), route('portal.callback'), stepUp: $confirm, freshLogin: $fresh);
    }

    /**
     * Rücksprung auswerten. Das Refresh-Token braucht das Portal nicht und widerruft es sofort.
     *
     * @return array{identity: Identity, claims: array<string, mixed>, passkey: bool, authenticated_at: int, confirm: bool, id_token: string}
     */
    public function finish(Request $request): array
    {
        $query = $request->query->all();
        // `code` und `state` nicht weitertragen: weder in die «vorherige Adresse» der Sitzung noch in Meldungen
        $request->query->replace([]);
        $request->server->set('QUERY_STRING', '');
        $provider = self::provider();
        $pending = AuthorizationRequest::pull($request, is_string($query['state'] ?? null) ? $query['state'] : '');
        if ($pending === null || ! hash_equals($pending['provider'], $provider->key)) {
            throw FederationFailed::because('state');
        }
        if (! hash_equals($pending['redirect_uri'], $request->url())) {
            throw FederationFailed::because('redirect_uri');
        }
        if (array_key_exists('error', $query)) {
            throw FederationFailed::because('denied');
        }
        $iss = $query['iss'] ?? null;
        if ($iss !== null && $iss !== $provider->issuer) {
            throw FederationFailed::because('issuer');   // RFC 9207: Antwort eines anderen Anbieters
        }
        $code = $query['code'] ?? null;
        if (! is_string($code) || $code === '' || strlen($code) > 4096) {
            throw FederationFailed::because('malformed');
        }
        $tokens = TokenClient::exchangeTokens($provider, Discovery::metadata($provider), $code, $pending['verifier'], $pending['redirect_uri']);
        if ($tokens->refreshToken !== null) {
            TokenClient::revoke($provider, $tokens->refreshToken);
        }
        $fresh = $pending['step_up'] || $pending['fresh_login'];
        [$identity, , $claims] = IdTokenVerifier::verifyWithClaims($provider, $tokens->idToken, $pending['nonce'], null, $fresh ? $pending['at'] : null);
        if ($fresh && ! $identity->freshFactor) {
            throw FederationFailed::because('login_not_fresh');   // offene Sitzung beim Anbieter statt neuer Anmeldung
        }
        $at = is_numeric($claims['auth_time'] ?? null) ? (int) $claims['auth_time'] : 0;

        return ['identity' => $identity, 'claims' => $claims, 'passkey' => ProviderFactor::passkey($provider, $claims),
            // eine vorgehende Uhr des Anbieters verlängert die Frist nicht
            'authenticated_at' => min($at, Carbon::now()->getTimestamp()), 'confirm' => $pending['step_up'], 'id_token' => $tokens->idToken];
    }

    /** Auch beim Anbieter abmelden (KONZEPT-ANMELDUNG §4c); scheitert das, ist die Sitzung im Portal trotzdem beendet. */
    public function endAtProvider(?string $idToken): bool
    {
        if ($idToken === null || ! self::configured()) {
            return false;
        }
        try {
            return TokenClient::endSession(self::provider(), $idToken, route('portal.login'));
        } catch (Throwable) {
            return false;
        }
    }

    /** Meldung an die Person: was geschehen ist und was sie tun kann, nie der technische Grund. */
    public static function message(FederationFailed $e): string
    {
        return match ($e->reason) {
            'denied' => 'Die Anmeldung wurde abgebrochen. Bitte nochmals versuchen.',
            'state', 'nonce', 'redirect_uri' => 'Die Anmeldung ist abgelaufen oder wurde in einem anderen Fenster begonnen. Bitte nochmals versuchen.',
            'login_not_fresh' => 'Der Anmeldedienst hat keine neue Bestätigung verlangt. Bitte nochmals versuchen.',
            'not_configured' => 'Die Anmeldung am Portal ist noch nicht eingerichtet. Bitte beim Betrieb melden.',
            default => 'Die Anmeldung hat nicht geklappt. Bitte in ein paar Minuten nochmals versuchen; hilft das nicht, beim Betrieb melden.',
        };
    }
}
