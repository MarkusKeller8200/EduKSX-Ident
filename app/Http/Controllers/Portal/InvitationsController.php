<?php

namespace App\Http\Controllers\Portal;

use App\Models\Invitation;
use App\Portal\PortalDates;
use App\Portal\PortalInvitations;
use App\Portal\PortalMail;
use App\Portal\PortalSession;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Einladungen (#152): Liste und Versand der Links durch die Schule, dazu die Seite der eingeladenen Person. */
final class InvitationsController extends PortalController
{
    public function index(): Response
    {
        return $this->list(null);
    }

    /** Antwort ohne Weiterleitung: So stehen die Links nie in der Sitzung, und Neuladen zeigt sie nicht nochmals. */
    public function store(Request $request, PortalInvitations $invitations): Response|RedirectResponse
    {
        $data = $request->validate(['addresses' => ['required', 'array', 'min:1', 'max:500'], 'addresses.*' => ['nullable', 'string', 'max:5000'], 'staff' => ['accepted'], 'mail' => ['boolean'], 'role' => ['nullable', 'string', 'max:120']],
            ['addresses.required' => 'Bitte mindestens eine E-Mail-Adresse angeben.', 'addresses.max' => 'Höchstens 500 Adressen auf einmal.',
                'staff.accepted' => 'Bitte bestätigen, dass alle Personen an der Schule arbeiten.']);
        $result = null;
        $response = $this->attempt('invitation.create', function () use ($invitations, $data, &$result): ?string {
            $result = $invitations->invite(array_values(array_filter($data['addresses'], is_string(...))), ($data['role'] ?? '') ?: null);

            return null;
        });

        if ($result === null) {
            return $response;
        }
        if (($data['mail'] ?? false) && PortalMail::available() && $result['created'] !== []) {
            // erst nach dem Speichern: Wer eine Mail erhält, hat auch eine gültige Einladung
            $sent = PortalMail::invitations($this->context->organization(), $result['created']);
            $this->context->record('invitation.mailed', null, ['sent' => count($sent), 'failed' => count($result['created']) - count($sent)], $sent === [] ? 'failed' : 'ok');
            // der Link einer verschickten Einladung steht nirgends mehr
            $result = [...$result, 'sent' => $sent, 'failed' => count($sent) < count($result['created']), 'created' => array_values(array_filter($result['created'], fn (array $c): bool => ! in_array($c['email'], $sent, true)))];
        }

        return $this->list($result);
    }

    public function withdraw(string $invitation, PortalInvitations $invitations): RedirectResponse
    {
        $current = $this->own(Invitation::class, $invitation);

        return $this->attempt('invitation.withdraw', function () use ($current, $invitations): string {
            $invitations->withdraw($current);

            return 'Einladung zurückgezogen. Der Link gilt nicht mehr.';
        });
    }

    /** @param  array{created: list<array{id: string, email: string, link: string}>, skipped: list<array{email: string, reason: string}>, sent?: list<string>, failed?: bool}|null  $issued */
    private function list(?array $issued): Response
    {
        $organization = $this->context->organization();
        $rows = fn () => Invitation::query()->where('organization_id', $organization->id)->orderByDesc('created_at')->orderByDesc('id');
        $open = $rows()->where('state', Invitation::OPEN)->where('expires_at', '>', now())->get();   // alle, sonst liesse sich eine ältere nicht mehr zurückziehen
        $ended = $rows()->where(fn ($q) => $q->where('state', '!=', Invitation::OPEN)->orWhere('expires_at', '<=', now()))->limit(500)->get();
        $limit = (int) config('ident.portal.invitations_per_day', 50);

        return Inertia::render('school/invitations', [
            'open' => $open->map(fn (Invitation $i): array => ['id' => $i->id, 'email' => $i->email, 'invited_by' => $this->actor($i->invited_by, ! $i->by_operator),
                'created_at' => PortalDates::show($i->created_at), 'expires_at' => PortalDates::show($i->expires_at),
                'role' => $i->noted_role === null ? null : $this->roles->label($i->noted_role, (string) $organization->id)])->values()->all(),
            'roles' => $this->roles->notable((string) $organization->id),
            'ended' => $ended->map(fn (Invitation $i): array => ['id' => $i->id, 'state' => $i->state === Invitation::OPEN ? Invitation::EXPIRED : $i->state,
                'person' => $i->accepted_by === null ? null : $this->actor($i->accepted_by), 'ended_at' => PortalDates::show($i->decided_at ?? $i->expires_at)])->values()->all(),
            'issued' => $issued === null ? null : ['sent' => [], 'failed' => false, ...$issued],
            'mail' => PortalMail::available(),
            'limit' => $limit,
            'free' => max(0, $limit - Invitation::query()->where('organization_id', $organization->id)->where('created_at', '>', now()->subDay())->count()),
            'days' => (int) config('ident.portal.invitation_days', 14),
            'keepDays' => PortalInvitations::KEEP_DAYS,
            'notice' => $organization->privacy_notice_version === null ? null : ['url' => $organization->privacy_notice_url, 'version' => $organization->privacy_notice_version],
        ]);
    }

    /** Seite der eingeladenen Person: Ohne eingelösten Link zeigt sie nichts über eine Einladung. */
    public function show(Request $request): Response
    {
        $invitation = PortalInvitations::pending($request->session());
        $identity = $invitation === null ? null : PortalInvitations::identity($request->session());

        return Inertia::render('invitation', [
            'invitation' => $invitation === null ? null : ['organization' => $invitation->organization->name, 'expires_at' => PortalDates::show($invitation->expires_at),
                'role' => $invitation->noted_role === null ? null : $this->roles->label($invitation->noted_role, (string) $invitation->organization_id),
                'notice' => ['url' => $invitation->organization->privacy_notice_url, 'version' => $invitation->organization->privacy_notice_version]],
            'identity' => $identity === null ? null : ['name' => $identity['name'], 'email' => $identity['email']],
        ]);
    }

    public function redeem(Request $request, PortalInvitations $invitations): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:200']]);

        return $invitations->enter($request->session(), $data['token']) ? redirect()->route('portal.invitation', [], 303)
            : redirect()->route('portal.invitation', [], 303)->with('error', 'Dieser Link gilt nicht oder nicht mehr. Bitte bei der Schule einen neuen verlangen.');
    }

    public function accept(Request $request, PortalInvitations $invitations): RedirectResponse
    {
        $data = $request->validate(['notice' => ['accepted'], 'version' => ['required', 'string', 'max:40']], ['notice.accepted' => 'Bitte bestätigen, dass Sie den Datenschutzhinweis gelesen haben.']);
        $invitation = PortalInvitations::pending($request->session());
        $identity = PortalInvitations::identity($request->session());
        if ($invitation === null || $identity === null) {
            return redirect()->route('portal.invitation', [], 303)->with('error', 'Bitte den Link aus der Einladung nochmals öffnen und neu anmelden.');
        }

        return $this->attempt('invitation.accept', function () use ($request, $invitations, $invitation, $identity, $data): string {
            $result = $invitations->accept($invitation, $identity, $data['version']);
            (new PortalSession($request->session()))->start((string) $result['account']->id, $identity['passkey'], $identity['at'], $identity['id_token']);
            Inertia::clearHistory();

            return $result['confirmed'] ? 'Willkommen! Sie gehören jetzt zu '.$invitation->organization->name.'.'
                : 'Danke! Ihre Schule muss die Zugehörigkeit noch bestätigen. Danach sehen Sie hier Ihre Rollen.';
        }, route('portal.home'));
    }

    /** Seite verlassen, ohne zu entscheiden: Die Einladung bleibt offen, und die gewöhnliche Anmeldung geht wieder. */
    public function later(Request $request): RedirectResponse
    {
        PortalInvitations::forget($request->session());

        return redirect()->route('portal.login', [], 303)->with('success', 'Nichts entschieden. Der Link gilt weiterhin.');
    }

    public function decline(Request $request, PortalInvitations $invitations): RedirectResponse
    {
        $invitation = PortalInvitations::pending($request->session());

        return $this->attempt('invitation.decline', function () use ($request, $invitations, $invitation): string {
            if ($invitation === null) {
                PortalInvitations::forget($request->session());
                throw new ProblemException(409, 'invitation_closed', 'Diese Einladung ist nicht mehr offen.');
            }
            $invitations->decline($invitation);
            PortalInvitations::forget($request->session());

            return 'Einladung abgelehnt. Ihre Adresse ist hier gelöscht. Haben Sie sich schon angemeldet, bleibt das Konto beim Anmeldedienst bestehen.';
        }, route('portal.invitation'));
    }
}
