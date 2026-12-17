<?php

namespace App\Http\Middleware;

use App\Zitadel\ReplayGuard;
use App\Zitadel\SignatureVerifier;
use Closure;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Route-Middleware `zitadel.signature:<ziel>` – Schlüssel aus config('ident.signing_keys.<ziel>'). Eine gültige
 * Signatur gilt genau einmal (#54): Die Wiederholung wird mit 409 abgewiesen, bevor der Aufruf etwas bewirkt. Endet
 * die Verarbeitung mit einem Serverfehler, wird der Eintrag zurückgenommen.
 */
final class VerifyZitadelSignature
{
    public function handle(Request $request, Closure $next, string $target): Response
    {
        $maxAge = (int) config('ident.signature_max_age', 300);
        $signature = (new SignatureVerifier($maxAge))->accepted($request, config("ident.signing_keys.$target"));
        if ($signature === null) {
            throw new ProblemException(401, 'invalid_signature', 'Signatur fehlt, ist falsch oder zu alt.');
        }
        $guard = new ReplayGuard($maxAge);
        if (! $guard->remember($target, $signature)) {
            throw new ProblemException(409, 'replayed_request', 'Dieser signierte Aufruf wurde bereits angenommen.');
        }
        // Scheitert die Verarbeitung, hat der Aufruf nichts bewirkt: Eintrag zurücknehmen, damit Zitadel neu zustellen kann
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $guard->forget($target, $signature);
            throw $e;
        }
        if ($response->getStatusCode() >= 500) {
            $guard->forget($target, $signature);
        }

        return $response;
    }
}
