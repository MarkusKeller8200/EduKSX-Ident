<?php

namespace App\Portal;

use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderLogin;
use EduKSX\Core\Federation\TokenClient;
use Illuminate\Http\Request;
use Throwable;

/**
 * Anmeldung am Portal über den Anbieter der Anmeldung (#150, VS4, VS5), gebaut aus den Bausteinen des Core: Authorization
 * Code mit PKCE, `state`, `nonce`, geprüftes ID-Token. Konto, Sitzung, Sperren und Protokoll sind Sache des Portals.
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

    /** Rücksprung auswerten: alle Prüfungen macht der Core (EduKSX-Core #514); das Refresh-Token widerruft er sofort. */
    public function finish(Request $request): ProviderLogin
    {
        return Federation::receive($request, self::provider());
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
        if ($e->outage) {
            // Störung beim Anmeldedienst: Text des Core (EduKSX-Core #627), immer deutsch wie das ganze Portal
            $contact = trim((string) config('eduksx.federation.support'));

            return (string) ($contact === '' ? __('eduksx::auth.federation_outage', [], 'de') : __('eduksx::auth.federation_outage_contact', ['contact' => $contact], 'de'));
        }

        return match ($e->reason) {
            'denied' => 'Die Anmeldung wurde abgebrochen. Bitte nochmals versuchen.',
            'state', 'nonce', 'redirect_uri' => 'Die Anmeldung ist abgelaufen oder wurde in einem anderen Fenster begonnen. Bitte nochmals versuchen.',
            'login_not_fresh' => 'Der Anmeldedienst hat keine neue Bestätigung verlangt. Bitte nochmals versuchen.',
            'not_configured' => 'Die Anmeldung am Portal ist noch nicht eingerichtet. Bitte beim Betrieb melden.',
            default => 'Die Anmeldung hat nicht geklappt. Bitte in ein paar Minuten nochmals versuchen; hilft das nicht, beim Betrieb melden.',
        };
    }
}
