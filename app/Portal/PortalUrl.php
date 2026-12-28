<?php

namespace App\Portal;

/** Adressen des Portals für andere Systeme und für Mails: aus `APP_URL`, nie aus den Kopfzeilen der Anfrage. */
final class PortalUrl
{
    /** Null, wenn das Portal ausgeschaltet ist oder keine https-Adresse hat. */
    public static function to(string $route): ?string
    {
        $parts = parse_url((string) config('app.url'));
        if (! (bool) config('ident.portal.enabled') || ! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return null;
        }

        return "https://{$parts['host']}".(isset($parts['port']) ? ":{$parts['port']}" : '').route($route, [], false);
    }
}
