<?php

namespace App\Http\Controllers\Portal;

use App\Access\TransitionClaims;
use App\Access\TransitionTransfers;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\TransitionClaim;
use App\Portal\PortalDates;
use App\Portal\PortalModuleRoles;
use App\Portal\PortalProposals;
use App\Portal\PortalRights;
use App\Portal\PortalSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Eigener Bereich (#150, VS15): eigene Zugehörigkeiten und Rollen, Wahl der Schule für die Verwaltung (VS6). */
final class HomeController extends PortalController
{
    public function show(Request $request, PortalRights $rights, TransitionClaims $claims): Response
    {
        $account = $this->context->account();
        $session = new PortalSession($request->session());
        $memberships = Membership::query()->where('account_id', $account->id)->whereIn('status', [Membership::CONFIRMED, Membership::PROPOSED])
            ->with('organization')->get()->sortBy(fn (Membership $m) => $m->organization?->name)->values();
        $assignments = RoleAssignment::query()->where('account_id', $account->id)->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED, RoleAssignment::REQUESTED])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))->orderBy('created_at')->get()->groupBy('organization_id');

        $confirmed = $memberships->where('status', Membership::CONFIRMED)->pluck('organization_id')->all();
        $organizations = Organization::query()->whereKey($assignments->keys()->diff($confirmed)->all())->orderBy('name')->get();

        $moduleRoles = PortalModuleRoles::own($account);
        $proposals = PortalProposals::own($account);

        return Inertia::render('home', [
            'memberships' => $memberships->map(function (Membership $m) use ($account, $rights, $assignments, $session, $moduleRoles, $proposals): array {
                /** @var Organization $organization */
                $organization = $m->organization;
                $manages = $rights->of($account, $organization) !== [];

                return ['organization_id' => $organization->id, 'organization' => $organization->name, 'status' => $m->status, 'source' => $m->source, 'since' => PortalDates::show($m->since()),
                    'roles' => ($assignments[$organization->id] ?? collect())->map(fn (RoleAssignment $a): array => ['id' => $a->id,
                        'label' => $this->roles->label($a->function_role, (string) $organization->id), 'state' => $a->state,
                        'future' => $a->valid_from > now(), 'from' => PortalDates::show($a->valid_from), 'until' => PortalDates::lastDay($a->valid_until)])->values()->all(),
                    'module_roles' => $moduleRoles[$organization->id] ?? [],
                    'proposals' => $proposals[$organization->id] ?? [],
                    'manages' => $manages, 'enabled' => $organization->portal_enabled_at !== null, 'current' => $session->organizationId() === $organization->id,
                    'notice' => $organization->privacy_notice_url];
            })->all(),
            // Zuweisungen ohne Zugehörigkeit (#37, UT12): mit aufnehmender Schule und Ende
            'transitions' => $organizations->flatMap(fn (Organization $o) => $assignments[$o->id]->filter(fn (RoleAssignment $a): bool => isset($a->scopes['transition']))
                ->map(fn (RoleAssignment $a): array => ['id' => $a->id, 'organization' => $o->name, 'label' => $this->roles->label($a->function_role, (string) $o->id),
                    'state' => $a->state, 'future' => $a->valid_from > now(), 'from' => PortalDates::show($a->valid_from), 'until' => PortalDates::lastDay($a->valid_until),
                    'notice' => $o->privacy_notice_url]))->values()->all(),
            // eingelöst, aber noch nicht bestätigt (#37, UT14): mit dem Kennzeichen, das auch die Schule sieht
            'claims' => array_map(fn (TransitionClaim $c): array => ['id' => $c->id, 'organization' => $c->transition->organization?->name, 'until' => PortalDates::lastDay($c->expires_at),
                'mark' => TransitionTransfers::mark($c->transition_id, $c->claim_id), 'notice' => $c->transition->organization?->privacy_notice_url], $claims->waiting($account)),
        ]);
    }

    /** Eine Organisation je Sitzung (VS6): Der Wechsel zu einer anderen Schule geht nur über eine neue Anmeldung. */
    public function choose(Request $request, PortalRights $rights): RedirectResponse
    {
        $data = $request->validate(['organization' => ['required', 'uuid']]);
        $session = new PortalSession($request->session());
        $organization = Organization::query()->find((string) $data['organization']);
        if ($organization === null || $organization->portal_enabled_at === null || $rights->of($this->context->account(), $organization) === []) {
            $this->context->record('refused', null, ['step' => 'choose'], 'denied');

            return back(303)->with('error', 'Diese Schule können Sie hier nicht verwalten.');
        }
        if (! $session->passkey()) {
            return back(303)->with('error', 'Für die Verwaltung braucht es eine Anmeldung mit Passkey.');
        }
        if ($session->organizationId() !== null && $session->organizationId() !== $organization->id) {
            return back(303)->with('error', 'Diese Sitzung gilt für eine andere Schule. Für den Wechsel bitte abmelden und neu anmelden.');
        }
        $session->chooseOrganization((string) $organization->id);
        $this->context->enter($organization, $rights->of($this->context->account(), $organization));
        $this->context->record('entered');

        return redirect()->route('portal.school', status: 303);
    }
}
