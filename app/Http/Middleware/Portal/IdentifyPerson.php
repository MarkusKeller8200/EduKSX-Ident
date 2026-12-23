<?php

namespace App\Http\Middleware\Portal;

use App\Models\Account;
use App\Models\Organization;
use App\Portal\PortalContext;
use App\Portal\PortalRights;
use App\Portal\PortalSession;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Person und Organisation der Sitzung bei jeder Anfrage neu bestimmen (#150, VS3, VS6): Ein gesperrtes oder gelöschtes
 * Konto und eine abgelaufene Sitzung enden sofort; verlorene Rechte gelten ab der nächsten Anfrage nicht mehr.
 */
final class IdentifyPerson
{
    public function __construct(private readonly PortalContext $context, private readonly PortalRights $rights) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->reset();
        $session = new PortalSession($request->session());
        $id = $session->accountId();
        if ($id !== null) {
            $account = $session->outlived() ? null : Account::query()->find($id);
            if ($account === null || PortalRights::locked($account)) {
                $session->end();
                Inertia::clearHistory();   // mit «Zurück» ist nach dem Ende der Sitzung nichts mehr lesbar
            } else {
                $this->context->identify($account);
                $organization = $session->organizationId() === null ? null : Organization::query()->find($session->organizationId());
                if ($organization !== null && $organization->portal_enabled_at !== null && $session->passkey()) {
                    $rights = $this->rights->of($account, $organization);
                    if ($rights !== []) {
                        $this->context->enter($organization, $rights);
                    }
                }
            }
        }

        return $next($request);
    }
}
