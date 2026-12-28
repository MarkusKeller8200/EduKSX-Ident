<?php

namespace App\Http\Controllers\Portal;

use App\Access\RoleAssignments;
use App\Access\TransitionClaims;
use App\Access\TransitionTransfers;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\TransitionTransfer;
use App\Portal\PortalContext;
use App\Portal\PortalMail;
use App\Portal\PortalReturn;
use App\Portal\PortalRights;
use App\Portal\PortalSession;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Übertritt im Portal (#37, UT14, UT16): Die Rechteverwaltung bestätigt mit frischem Passkey, was die Registry übergeben
 * hat, und eine Person löst ihren Code ein. Weder die Übergabe noch der Code gibt für sich ein Recht.
 */
final class TransitionController extends PortalController
{
    private const EXPIRED = 'expired';

    /** Die Kennung der Übergabe geht aus der Adresse sofort in die Sitzung und bleibt dort über die Anmeldung hinweg. */
    public function confirm(Request $request, TransitionTransfers $transfers, PortalRights $rights): Response|RedirectResponse
    {
        $id = $request->query('transfer');
        if ($id !== null) {
            if (is_string($id) && Str::isUuid($id)) {
                PortalReturn::remember($request->session(), strtolower($id));
            } else {
                PortalReturn::forget($request->session());
            }

            return redirect()->route('portal.transition.confirm', [], 303);
        }
        if (! $this->context->known()) {
            PortalReturn::aim($request->session(), 'bestaetigen');

            return redirect()->route('portal.login', [], 303)->with('error', 'Bitte zuerst anmelden. Danach geht es mit der Bestätigung weiter.');
        }
        $transfer = $this->open($request, $transfers, $rights);
        if (is_string($transfer)) {
            return Inertia::render('transition/confirm', ['state' => $transfer]);
        }

        return $this->page('ready', $transfer, $transfers->preview($transfer, $this->context->account()));
    }

    /** Antwort ohne Weiterleitung: Das Ergebnis steht nur einmal auf der Seite und nie in der Sitzung. */
    public function store(Request $request, TransitionTransfers $transfers, PortalRights $rights): Response|RedirectResponse
    {
        $data = $request->validate(['transfer' => ['required', 'uuid'], 'entries' => ['required', 'array', 'min:1', 'max:200'], 'entries.*' => ['integer', 'min:0', 'max:199'], 'shown' => ['required', 'string', 'max:40000']],
            ['entries.required' => 'Bitte mindestens einen Eintrag stehen lassen oder abbrechen.']);
        $transfer = $this->open($request, $transfers, $rights);
        // eine zweite Übergabe in einem anderen Fenster: bestätigt wird nur, was diese Seite gezeigt hat
        $shown = is_string($transfer) ? null : $this->shown((string) $data['shown'], $transfer);
        if (is_string($transfer) || $shown === null || $transfer->id !== strtolower((string) $data['transfer'])) {
            return redirect()->route('portal.transition.confirm', [], 303)->with('error', 'Diese Übergabe lässt sich nicht mehr bestätigen.');
        }
        if ((new PortalSession($request->session()))->freshUntil() === null) {
            $this->context->record('refused', null, ['step' => 'transition.confirm', 'cause' => 'not_fresh'], 'denied');

            return back(303)->with('error', 'Die Bestätigung mit Passkey ist abgelaufen. Bitte oben neu bestätigen und den Schritt wiederholen.');
        }
        $rows = null;
        $response = $this->attempt('transition.confirm', function () use ($transfers, $transfer, $data, $shown, &$rows): ?string {
            $rows = DB::transaction(function () use ($transfers, $transfer, $data, $shown): array {
                $rows = $transfers->confirm($transfer, $this->context->account(), array_values(array_map(intval(...), $data['entries'])), $shown, PortalContext::reference());
                foreach (array_merge(...array_column($rows, 'replaced')) as $id) {
                    $this->context->record('assignment.revoked', ['type' => 'assignment', 'id' => $id], ['cause' => 'replaced']);
                }
                $made = array_values(array_filter(array_column($rows, 'assignment')));
                foreach ($made as $assignment) {
                    $this->context->record('assignment.granted', ['type' => 'assignment', 'id' => (string) $assignment->id],
                        ['role' => $assignment->function_role, 'account_id' => $assignment->account_id, 'scopes' => array_values(array_diff(array_keys($assignment->scopes), ['transition_case']))]);
                }
                $this->context->record('transition.confirmed', ['type' => 'transition', 'id' => $transfer->transition_id],
                    ['received' => count($transfer->entries), 'selected' => count($rows), 'granted' => count($made)]);

                return $rows;
            }, 3);

            return null;
        });
        if ($rows === null) {
            return $response;
        }
        PortalReturn::forget($request->session());
        foreach ($rows as $row) {
            if ($row['assignment'] !== null) {
                PortalMail::transitionGranted($this->context->organization(), $row['assignment']->account, $this->roles->label($row['role'], $this->context->organizationId()), $row['until']);
            }
        }

        return $this->page('done', $transfer, $rows);
    }

    /** Abbrechen: zurück zur Registry, dort bleibt die Auswahl stehen. */
    public function cancel(Request $request, TransitionTransfers $transfers, PortalRights $rights): HttpResponse
    {
        $transfer = $this->open($request, $transfers, $rights);
        if (is_string($transfer)) {
            PortalReturn::forget($request->session());

            return redirect()->route('portal.home', [], 303)->with('success', 'Abgebrochen. Es ist nichts entstanden.');
        }
        if ($transfer->id !== strtolower((string) $request->string('transfer'))) {
            return redirect()->route('portal.transition.confirm', [], 303)->with('error', 'Inzwischen ist eine andere Übergabe offen. Bitte prüfen.');
        }
        PortalReturn::forget($request->session());
        $transfers->cancel($transfer);
        $this->context->record('transition.cancelled', ['type' => 'transition', 'id' => $transfer->transition_id]);

        return Inertia::location((string) self::back($transfer));
    }

    /** Einlöseseite: Der Code steht hinter «#» und kommt erst nach der Anmeldung mit dem Formular. */
    public function redeem(): Response
    {
        return Inertia::render('transition/redeem', ['named' => $this->context->known() && trim((string) $this->context->account()->display_name) !== '']);
    }

    public function claim(Request $request, TransitionClaims $claims, RoleAssignments $assignments): RedirectResponse
    {
        $code = $request->input('code');
        $account = $this->context->account();
        $claim = is_string($code) && ! $assignments->isPupilOrGuardian($account) ? $claims->redeem($account, $code) : null;
        $this->context->record('transition.redeemed', $claim === null ? null : ['type' => 'transition', 'id' => $claim->transition_id], [], $claim === null ? 'denied' : 'ok');

        return $claim === null
            ? redirect()->route('portal.transition.redeem', [], 303)->with('error', 'Dieser Link gilt nicht oder nicht mehr. Bitte bei der Schule nachfragen, die ihn geschickt hat.')
            : redirect()->route('portal.home', [], 303)->with('success', 'Eingelöst. Die aufnehmende Schule muss den Zugang noch bestätigen; bis dahin haben Sie noch keine Rechte.');
    }

    public function withdraw(string $claim, TransitionClaims $claims): RedirectResponse
    {
        $ended = $claims->withdraw($this->context->account(), $claim);
        if ($ended === null) {
            return redirect()->route('portal.home', [], 303)->with('error', 'Dieser Vorschlag ist nicht mehr offen.');
        }
        $this->context->record('transition.withdrawn', ['type' => 'transition', 'id' => $ended->transition_id]);

        return redirect()->route('portal.home', [], 303)->with('success', 'Zurückgezogen. Die Schule sieht Ihren Namen nicht mehr.');
    }

    /**
     * Gemerkte Übergabe, wenn diese Person sie bestätigen darf; sonst der Grund für die Seite. Ist noch keine Schule
     * gewählt, gilt die Sitzung danach für die aufnehmende (VS6).
     */
    private function open(Request $request, TransitionTransfers $transfers, PortalRights $rights): TransitionTransfer|string
    {
        $id = PortalReturn::transfer($request->session());
        $transfer = $id === null ? null : $transfers->find($id);
        if ($transfer === null) {
            return self::EXPIRED;
        }
        /** @var Organization $organization */
        $organization = $transfer->transition->organization;
        $given = $organization->portal_enabled_at === null ? [] : $rights->of($this->context->account(), $organization);
        if (! in_array(AccessAdministration::ASSIGNMENTS_CREATE, $given, true)) {
            $this->context->record('refused', null, ['step' => 'transition.confirm', 'cause' => 'portal_missing_right'], 'denied');

            return 'forbidden';
        }
        $session = new PortalSession($request->session());
        if ($session->organizationId() !== null && $session->organizationId() !== $organization->id) {
            return 'other_school';
        }
        if (! $session->passkey()) {
            return 'passkey';
        }
        if (! $this->context->inSchool()) {
            $session->chooseOrganization((string) $organization->id);
            $this->context->enter($organization, $given);
            $this->context->record('entered');
        }

        return $transfer;
    }

    /** @param  list<array{index: int, name: ?string, role: string, until: string, mark: string, lead: bool, single: bool, bound: bool, coded: bool, possible: bool, refusable: bool, replaced: list<string>, assignment: ?RoleAssignment}>  $rows */
    private function page(string $state, TransitionTransfer $transfer, array $rows): Response
    {
        return Inertia::render('transition/confirm', [
            'state' => $state,
            'transfer' => $transfer->id,
            'receiving' => $this->context->organization()->name,
            'transition' => $transfer->transition_id,
            'expires' => $transfer->expires_at->getTimestamp(),
            'shown' => $state === 'ready' ? $this->seal($transfer, $rows) : null,
            'back' => $state === 'done' ? self::back($transfer) : null,
            'entries' => array_map(fn (array $row): array => ['role' => $this->roles->label($row['role'], $this->context->organizationId()), 'replaced' => $row['replaced'] !== []] + array_diff_key($row, ['assignment' => true]), $rows),
        ]);
    }

    /**
     * Was die Seite gezeigt hat, verschlüsselt an die Seite: Bestätigt wird nur, wessen Namen die Person gesehen hat, auch
     * wenn ein anderer Eintrag inzwischen möglich wäre.
     *
     * @param  list<array{index: int, replaced: list<string>, assignment: ?RoleAssignment, ...}>  $rows
     */
    private function seal(TransitionTransfer $transfer, array $rows): string
    {
        $seen = [];
        foreach ($rows as $row) {
            if ($row['assignment'] !== null) {
                $seen[$row['index']] = TransitionTransfers::seen($row['assignment']->account_id, $row['replaced']);
            }
        }

        return Crypt::encryptString((string) json_encode(['transfer' => $transfer->id, 'actor' => $this->context->account()->id, 'seen' => (object) $seen]));
    }

    /** @return array<int, string>|null */
    private function shown(string $sealed, TransitionTransfer $transfer): ?array
    {
        try {
            $data = json_decode(Crypt::decryptString($sealed), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($data) && ($data['transfer'] ?? null) === $transfer->id && ($data['actor'] ?? null) === $this->context->account()->id && is_array($data['seen'] ?? null) ? $data['seen'] : null;
    }

    /** Eingetragene Rücksprungadresse der Instanz mit der Kennung der Übergabe als einziger Angabe (UT16). */
    private static function back(TransitionTransfer $transfer): ?string
    {
        $url = $transfer->instance->return_url;

        return $url === null ? null : "{$url}?transfer_id={$transfer->id}";
    }
}
