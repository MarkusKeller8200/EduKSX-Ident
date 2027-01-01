<?php

namespace App\Http\Middleware\Portal;

use App\Portal\PortalContext;
use App\Portal\PortalSession;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zugang zu einem Bereich (#150): `person` = angemeldet, `school` = Organisation gewählt und mindestens ein Recht der
 * Rechteverwaltung, `operator` = Betreiberperson. Beide Verwaltungsbereiche verlangen den Passkey-Beleg (VS4); ohne ihn
 * gibt es kein Ausweichen auf einen schwächeren Faktor. Jede ändernde Anfrage dort braucht eine frische Bestätigung
 * (VS5). Rechte ab dem zweiten Wert: Eines davon genügt.
 */
final class RequirePortal
{
    /** @var list<string> Abfragen: POST, damit Name, E-Mail-Adresse und Geschäftsnummer nie in einer Adresse stehen; sie ändern nichts */
    private const SEARCHES = ['portal.people.search', 'portal.operator.accounts.search', 'portal.audit.purpose'];

    public function __construct(private readonly PortalContext $context) {}

    public function handle(Request $request, Closure $next, string $area, string ...$rights): Response
    {
        if (! $this->context->known()) {
            return $this->to($request, route('portal.login'), 'Bitte zuerst anmelden.');
        }
        if ($area === 'person') {
            return $next($request);
        }
        $session = new PortalSession($request->session());
        if (! $session->passkey()) {
            return $this->to($request, route('portal.home'), 'Für die Verwaltung braucht es eine Anmeldung mit Passkey.');
        }
        if ($area === 'operator') {
            if ($this->context->operator() === null) {
                $this->context->record('refused', null, ['area' => 'operator'], 'denied');
                abort(403);
            }
            $this->context->operate();
        } elseif (! $this->context->inSchool()) {
            return $this->to($request, route('portal.home'), 'Bitte zuerst eine Schule wählen.');
        } elseif ($rights !== [] && array_intersect($rights, $this->context->rights()) === []) {
            $this->context->record('refused', null, ['route' => (string) $request->route()?->getName()], 'denied');
            abort(403);
        }
        if (! $request->isMethodSafe() && ! $request->routeIs(...self::SEARCHES) && $session->freshUntil() === null) {
            $this->context->record('refused', null, ['route' => (string) $request->route()?->getName(), 'cause' => 'not_fresh'], 'denied');

            return back(303)->with('error', 'Die Bestätigung mit Passkey ist abgelaufen. Bitte oben neu bestätigen und den Schritt wiederholen.');
        }

        return $next($request);
    }

    private function to(Request $request, string $url, string $message): Response
    {
        $request->session()->flash('error', $message);

        return $request->header('X-Inertia') && ! $request->isMethodSafe() ? Inertia::location($url) : redirect($url, 303);
    }
}
