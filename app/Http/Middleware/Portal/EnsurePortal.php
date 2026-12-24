<?php

namespace App\Http\Middleware\Portal;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/** Ausgeschaltetes Portal gibt es nicht (404). Antworten mit Personendaten bleiben in keinem Zwischenspeicher. */
final class EnsurePortal
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('ident.portal.enabled'), 404);
        app()->setLocale('de');   // Meldungen zu Eingaben (lang/de)
        Vite::useCspNonce();   // Skripte nur mit Einmalwert dieser Antwort (portal.blade.php)
        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
