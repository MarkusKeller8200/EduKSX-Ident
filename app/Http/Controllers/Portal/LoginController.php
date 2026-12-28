<?php

namespace App\Http\Controllers\Portal;

use App\Models\Account;
use App\Portal\PortalInvitations;
use App\Portal\PortalLogin;
use App\Portal\PortalReturn;
use App\Portal\PortalRights;
use App\Portal\PortalSession;
use EduKSX\Core\Federation\FederationFailed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Anmelden, frisch bestätigen und abmelden (#150, VS4, VS5). Meldungen verraten nie, ob es ein Konto gibt. */
final class LoginController extends PortalController
{
    private const RETURN = 'portal_return';

    public function show(): Response|RedirectResponse
    {
        if ($this->context->known()) {
            return redirect()->route('portal.home');
        }
        Inertia::clearHistory();   // auch eine still abgelaufene Sitzung hinterlässt nichts Lesbares im Verlauf

        return Inertia::render('login', ['configured' => PortalLogin::configured()]);
    }

    public function start(Request $request, PortalLogin $login): RedirectResponse
    {
        // eine Annahme braucht Name und Adresse der Person, die gewöhnliche Anmeldung nicht
        PortalReturn::aim($request->session(), $request->query('ziel'));   // Übertritt (#37): zurück auf die Seite, die zur Anmeldung schickte
        $invited = PortalInvitations::pending($request->session()) !== null;

        return $this->away($request, fn (): string => $login->start($request, fresh: $request->boolean('neu'), profile: $invited));
    }

    /** Frische Bestätigung; danach zurück auf die Seite, von der die Person kam. */
    public function confirm(Request $request, PortalLogin $login): RedirectResponse
    {
        $return = (string) $request->query('zurueck', '');
        $request->session()->put(self::RETURN, preg_match('#^/portal(/[A-Za-z0-9_-]+)*$#D', $return) === 1 ? $return : null);

        return $this->away($request, fn (): string => $login->start($request, confirm: true));
    }

    public function callback(Request $request, PortalLogin $login): RedirectResponse
    {
        $session = new PortalSession($request->session());
        try {
            $result = $login->finish($request);
        } catch (FederationFailed $e) {
            $this->context->record('login_failed', null, ['cause' => $e->reason], 'failed');

            return redirect()->route($this->context->known() ? 'portal.home' : 'portal.login')->with('error', PortalLogin::message($e));
        }
        $account = Account::query()->where('issuer', $result['identity']->issuer)->where('subject', $result['identity']->subject)->first();
        if ($account !== null && PortalRights::locked($account)) {
            $account = null;
            $locked = true;
        }
        if ($result['confirm']) {
            return $this->confirmed($request, $session, $account, $result['passkey'], $result['authenticated_at']);
        }
        $invitation = isset($locked) ? null : PortalInvitations::pending($request->session());
        if ($invitation !== null) {
            // noch kein Konto und keine Anmeldung: Beides entsteht erst mit der ausdrücklichen Annahme (EL5)
            PortalInvitations::remember($request->session(), $result);

            return redirect()->route('portal.invitation');
        }
        if ($account === null) {
            $this->context->record('login_failed', null, ['cause' => 'no_access'], 'denied');

            return redirect()->route('portal.login')->with('error', 'Mit dieser Anmeldung gibt es im Portal noch keinen Zugang. Gehören Sie zu einer Schule, hilft deren Admin-Person weiter.');
        }
        $next = PortalReturn::carry($request->session(), fn () => $session->start((string) $account->id, $result['passkey'], $result['authenticated_at'], $result['id_token']));
        Inertia::clearHistory();
        $this->context->identify($account);
        $this->context->record('login', null, ['passkey' => $result['passkey']]);

        return redirect()->route($next);
    }

    private function confirmed(Request $request, PortalSession $session, ?Account $account, bool $passkey, int $at): RedirectResponse
    {
        $return = $request->session()->pull(self::RETURN);
        $to = redirect(is_string($return) ? $return : route('portal.home'));
        if (! $this->context->known()) {
            return redirect()->route('portal.login')->with('error', 'Die Sitzung ist abgelaufen. Bitte neu anmelden.');
        }
        if ($account === null || $account->id !== $this->context->account()->id) {
            $this->context->record('confirm_failed', null, ['cause' => 'other_account'], 'denied');

            return $to->with('error', 'Bestätigt hat ein anderes Konto. Bitte mit dem angemeldeten Konto bestätigen.');
        }
        if (! $passkey) {
            $this->context->record('confirm_failed', null, ['cause' => 'no_passkey'], 'denied');

            return $to->with('error', 'Die Bestätigung braucht einen Passkey. Eine Anmeldung mit Passwort oder nur über Edulog genügt nicht.');
        }
        $session->confirm($at);
        $this->context->record('confirmed');

        return $to->with('success', 'Mit Passkey bestätigt. Änderungen sind jetzt 10 Minuten lang möglich.');
    }

    public function logout(Request $request, PortalLogin $login): HttpResponse
    {
        $session = new PortalSession($request->session());
        $idToken = $session->idToken();
        $known = $this->context->known();
        if ($known) {
            $this->context->record('logout');
        }
        $session->end();
        Inertia::clearHistory();   // mit «Zurück» sind keine Personendaten mehr lesbar
        $ended = $login->endAtProvider($idToken);
        $request->session()->flash($ended || ! $known ? 'success' : 'error', $ended || ! $known ? 'Sie sind abgemeldet.'
            : 'Sie sind im Portal abgemeldet. Beim Anmeldedienst läuft die Sitzung noch; an einem geteilten Gerät bitte das Browserfenster schliessen.');

        return Inertia::location(route('portal.login'));
    }

    private function away(Request $request, callable $url): RedirectResponse
    {
        try {
            return redirect()->away($url());
        } catch (FederationFailed $e) {
            return redirect()->route($this->context->known() ? 'portal.home' : 'portal.login')->with('error', PortalLogin::message($e));
        }
    }
}
