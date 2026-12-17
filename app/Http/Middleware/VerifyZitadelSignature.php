<?php

namespace App\Http\Middleware;

use App\Zitadel\ReplayGuard;
use App\Zitadel\SignatureVerifier;
use Closure;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-Middleware `zitadel.signature:<ziel>` – Schlüssel aus config('ident.signing_keys.<ziel>'). Eine gültige
 * Signatur gilt genau einmal (#54): Die Wiederholung wird mit 409 abgewiesen, bevor der Aufruf etwas bewirkt.
 */
final class VerifyZitadelSignature
{
    public function handle(Request $request, Closure $next, string $target): Response
    {
        $verifier = new SignatureVerifier((int) config('ident.signature_max_age', 300));
        if (! $verifier->verify($request, config("ident.signing_keys.$target"))) {
            throw new ProblemException(401, 'invalid_signature', 'Signatur fehlt, ist falsch oder zu alt.');
        }
        $maxAge = (int) config('ident.signature_max_age', 300);
        if (! (new ReplayGuard($maxAge))->remember($target, (string) $request->header('ZITADEL-Signature', ''))) {
            throw new ProblemException(409, 'replayed_request', 'Dieser signierte Aufruf wurde bereits angenommen.');
        }

        return $next($request);
    }
}
