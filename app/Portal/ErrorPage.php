<?php

namespace App\Portal;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fehlerseite des Portals (#190). Sie nennt nie die aufgerufene Adresse und keinen Grund aus der Anwendung. Alles ausserhalb
 * von `/portal`, Antworten als JSON und die Entwicklungsansicht bei Fehler 500 bleiben unverändert.
 */
final class ErrorPage
{
    private const STATUS = [403, 404, 405, 429, 500, 503];

    public static function for(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();
        if (! config('ident.portal.enabled') || ! $request->is('portal', 'portal/*') || $request->expectsJson()) {
            return $response;
        }
        if ($status === 419) {
            return back(303)->with('error', 'Die Seite war zu lange offen. Bitte den Schritt wiederholen.');
        }
        if (! in_array($status, self::STATUS, true) || ($status === 500 && config('app.debug'))) {
            return $response;
        }
        // eine unbekannte Adresse durchläuft die Gruppe `portal` nicht
        Inertia::setRootView('portal');
        Vite::useCspNonce();
        $page = Inertia::render('error', ['status' => $status])->toResponse($request)->setStatusCode($status);
        foreach (['Retry-After', 'Allow'] as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }
        $page->headers->set('Cache-Control', 'no-store');

        return $page;
    }
}
