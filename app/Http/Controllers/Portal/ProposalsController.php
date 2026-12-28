<?php

namespace App\Http\Controllers\Portal;

use App\Access\AccessProposals;
use App\Access\OrganizationAccess;
use App\Access\RoleAssignments;
use App\Models\AccessProposal;
use App\Models\AccessProposalTransfer;
use App\Models\Membership;
use App\Portal\PortalDates;
use App\Portal\PortalMail;
use App\Portal\PortalProposals;
use App\Portal\PortalReturn;
use App\Portal\PortalRights;
use App\Portal\PortalRoles;
use App\Portal\PortalSession;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lokal geführte Rollen aus einem Modul übernehmen (#159, KONZEPT-ROLLEN §8n): Die Rechteverwaltung bestätigt zuerst die
 * Übergabe mit frischem Passkey und entscheidet danach je Vorschlag. Beides gibt für sich noch kein Recht.
 */
final class ProposalsController extends PortalController
{
    private const SHOWN = 50;

    /** Die Kennung der Übergabe geht aus der Adresse sofort in die Sitzung und bleibt dort über die Anmeldung hinweg. */
    public function takeover(Request $request, AccessProposals $proposals, PortalRights $rights): Response|RedirectResponse
    {
        $id = $request->query('transfer');
        if ($id !== null) {
            if (is_string($id) && Str::isUuid($id)) {
                PortalReturn::remember($request->session(), strtolower($id));
            } else {
                PortalReturn::forget($request->session());
            }

            return redirect()->route('portal.takeover.confirm', [], 303);
        }
        if (! $this->context->known()) {
            PortalReturn::aim($request->session(), 'uebernehmen');

            return redirect()->route('portal.login', [], 303)->with('error', 'Bitte zuerst anmelden. Danach geht es mit der Übernahme weiter.');
        }
        $transfer = $this->open($request, $proposals, $rights);
        if (is_string($transfer)) {
            return Inertia::render('takeover', ['state' => $transfer]);
        }

        return Inertia::render('takeover', ['state' => 'ready', 'transfer' => $transfer->id, 'school' => $transfer->organization->name, 'module' => PortalRoles::moduleName($transfer->instance->module),
            'expires' => $transfer->expires_at->getTimestamp(), 'days' => AccessProposals::DAYS,
            'entries' => array_map(fn (array $row): array => array_diff_key($row, ['account' => true]), $proposals->rows($transfer))]);
    }

    public function accept(Request $request, AccessProposals $proposals, PortalRights $rights): RedirectResponse
    {
        $transfer = $this->open($request, $proposals, $rights);
        // eine zweite Übergabe in einem anderen Fenster: bestätigt wird nur, was diese Seite gezeigt hat
        if (is_string($transfer) || $transfer->id !== strtolower((string) $request->string('transfer'))) {
            return redirect()->route('portal.takeover.confirm', [], 303)->with('error', 'Diese Übergabe lässt sich nicht mehr bestätigen.');
        }
        if ((new PortalSession($request->session()))->freshUntil() === null) {
            $this->context->record('refused', null, ['step' => 'proposal.accept', 'cause' => 'not_fresh'], 'denied');

            return back(303)->with('error', 'Die Bestätigung mit Passkey ist abgelaufen. Bitte oben neu bestätigen und den Schritt wiederholen.');
        }

        return $this->attempt('proposal.accept', function () use ($request, $proposals, $transfer): string {
            $result = DB::transaction(function () use ($proposals, $transfer): array {
                $result = $proposals->accept($transfer);
                $this->context->record('proposal.accepted', ['type' => 'module', 'id' => (string) $transfer->instance->module_id],
                    ['module' => $transfer->instance->module->module_key, 'received' => count($transfer->entries), 'created' => $result['created'], 'refused' => $result['refused']]);

                return $result;
            }, 3);
            PortalReturn::forget($request->session());

            return $result['created'] === 1 ? 'Ein Vorschlag ist angelegt. Er gilt erst, wenn Sie ihn übernehmen.' : "{$result['created']} Vorschläge sind angelegt. Sie gelten erst, wenn Sie sie übernehmen.";
        }, route('portal.proposals'));
    }

    public function cancel(Request $request, AccessProposals $proposals, PortalRights $rights): RedirectResponse
    {
        $transfer = $this->open($request, $proposals, $rights);
        if (! is_string($transfer) && $transfer->id !== strtolower((string) $request->string('transfer'))) {
            return redirect()->route('portal.takeover.confirm', [], 303)->with('error', 'Inzwischen ist eine andere Übergabe offen. Bitte prüfen.');
        }
        PortalReturn::forget($request->session());
        if (! is_string($transfer)) {
            $proposals->cancel($transfer);
            $this->context->record('proposal.cancelled', ['type' => 'module', 'id' => (string) $transfer->instance->module_id], ['module' => $transfer->instance->module->module_key]);
        }

        return redirect()->route('portal.home', [], 303)->with('success', 'Abgebrochen. Es ist nichts entstanden.');
    }

    public function index(AccessProposals $proposals, OrganizationAccess $access): Response
    {
        $query = AccessProposal::pending()->where('organization_id', $this->context->organizationId())
            ->whereIn('account_id', Membership::query()->where('organization_id', $this->context->organizationId())->where('status', Membership::CONFIRMED)->select('account_id'));
        $actor = (string) $this->context->account()->id;

        return Inertia::render('school/proposals', [
            'total' => (clone $query)->count(),
            'rows' => $access->remembering(fn (): array => $query->with(['module', 'organization', 'account'])->orderBy('expires_at')->orderBy('id')->limit(self::SHOWN)->get()
                ->map(fn (AccessProposal $p): array => ['id' => $p->id, 'person' => self::name($p->account), 'login' => self::login($p->account), 'module' => PortalRoles::moduleName($p->module), 'role' => $p->role,
                    'limit' => $p->valid_until, 'open_until' => PortalDates::lastDay($p->expires_at), 'own' => $p->account_id === $actor, ...$proposals->choices($p, $actor)])->all()),
        ]);
    }

    public function confirm(Request $request, string $proposal, PortalProposals $decide): RedirectResponse
    {
        /** @var array{role?: ?string, until?: ?string, basis?: ?string} $data */
        $data = $request->validate(['role' => ['nullable', 'string', 'max:120'], 'until' => ['nullable', 'date_format:Y-m-d'],
            'basis' => ['nullable', 'string', 'max:100', 'regex:'.RoleAssignments::REFERENCE]], ['basis.regex' => 'Bitte eine Referenz ohne Leerzeichen angeben.', 'until.date_format' => 'Bitte ein gültiges Datum angeben.']);
        $current = $this->own(AccessProposal::class, $proposal);

        return $this->attempt('proposal.confirm', function () use ($current, $data, $decide): string {
            $active = $decide->confirm($current, ($data['role'] ?? '') ?: null, $data['until'] ?? null, $data['basis'] ?? null);
            PortalMail::proposalDecided($this->context->organization(), $current->account, PortalRoles::moduleName($current->module), $active ? AccessProposal::CONFIRMED : AccessProposal::REQUESTED);

            return $active ? 'Übernommen. Die Rolle gilt ab der nächsten Anmeldung der Person.' : 'Beantragt. Die Rolle gilt, sobald eine zweite Person sie genehmigt.';
        });
    }

    public function reject(string $proposal, PortalProposals $decide): RedirectResponse
    {
        $current = $this->own(AccessProposal::class, $proposal);

        return $this->attempt('proposal.reject', function () use ($current, $decide): string {
            $decide->reject($current);
            PortalMail::proposalDecided($this->context->organization(), $current->account, PortalRoles::moduleName($current->module), AccessProposal::REJECTED);

            return 'Vorschlag abgelehnt.';
        });
    }

    /** Gemerkte Übergabe, wenn diese Person sie bestätigen darf; sonst der Grund für die Seite (UE2). */
    private function open(Request $request, AccessProposals $proposals, PortalRights $rights): AccessProposalTransfer|string
    {
        $id = PortalReturn::transfer($request->session());
        $transfer = $id === null ? null : $proposals->find($id);
        if ($transfer === null) {
            return 'expired';
        }
        $given = $rights->of($this->context->account(), $transfer->organization);
        if (! in_array(AccessAdministration::ASSIGNMENTS_CREATE, $given, true)) {
            $this->context->record('refused', null, ['step' => 'proposal.accept', 'cause' => 'portal_missing_right'], 'denied');

            return 'forbidden';
        }
        $session = new PortalSession($request->session());
        if ($session->organizationId() !== null && $session->organizationId() !== $transfer->organization_id) {
            return 'other_school';
        }
        if (! $session->passkey()) {
            return 'passkey';
        }
        if (! $this->context->inSchool()) {
            $session->chooseOrganization($transfer->organization_id);
            $this->context->enter($transfer->organization, $given);
            $this->context->record('entered');
        }

        return $transfer;
    }
}
