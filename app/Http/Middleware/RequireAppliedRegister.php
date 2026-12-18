<?php

namespace App\Http\Middleware;

use App\Accounts\RegisterGuard;
use Closure;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ident nimmt keine Anfragen an die API an, solange das Löschregister nicht angewendet ist (#84, M1): Sonst könnten
 * zurückgespielte, schon gelöschte Personen wieder Rollen erhalten oder in Antworten erscheinen. 503 mit Retry-After;
 * `tick` wendet das Register innert einer Minute an, ein defektes Register braucht den Notfallablauf (BETRIEB.md §10).
 */
final class RequireAppliedRegister
{
    public function __construct(private readonly RegisterGuard $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->guard->applied()) {
            throw new ProblemException(503, 'service_unavailable', 'Ident ist vorübergehend nicht bereit.', ['Retry-After' => '60']);
        }

        return $next($request);
    }
}
