<?php

namespace App\Http\Controllers\Portal;

use App\Access\AssignmentReview;
use App\Access\RoleAssignments;
use App\Access\TransitionGuests;
use App\Access\TransitionTransfers;
use App\Membership\MembershipTerms;
use App\Models\AccessConfiguration;
use App\Models\Membership;
use App\Models\RoleAssignment;
use App\Portal\PortalAssignments;
use App\Portal\PortalDates;
use App\Portal\PortalMail;
use EduKSX\Core\Access\AccessAdministration;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Rollen vergeben, Anträge der zweiten Person, Überprüfung (#151, VS8, VS9). */
final class AssignmentsController extends PortalController
{
    public function store(Request $request, string $membership, PortalAssignments $assignments): RedirectResponse
    {
        $current = $this->own(Membership::class, $membership);
        $data = $request->validate(['role' => ['required', 'string', 'max:120'], 'scope' => ['nullable', 'string', 'max:40'], 'scope_id' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'until' => ['nullable', 'date_format:Y-m-d'], 'basis' => ['nullable', 'string', 'max:100', 'regex:'.RoleAssignments::REFERENCE]],
            ['role.required' => 'Bitte eine Rolle wählen.', 'basis.regex' => 'Nur eine Referenz ohne Leerzeichen, z. B. V-2026-14. Keine Namen und Gründe.',
                'from.date_format' => 'Bitte ein gültiges Datum angeben.', 'until.date_format' => 'Bitte ein gültiges Datum angeben.']);

        return $this->attempt('assignment.grant', function () use ($current, $data, $assignments): string {
            abort_if($current->account === null, 404);
            /** @var array{role: string} $data */
            $assignment = $assignments->grant($current->account, $data);
            $label = $this->roles->label($assignment->function_role, $this->context->organizationId());

            return $assignment->state === RoleAssignment::REQUESTED ? "«{$label}» ist beantragt. Die Rolle gilt, sobald eine zweite Person sie genehmigt." : "«{$label}» ist vergeben.";
        });
    }

    public function act(Request $request, string $assignment, string $action, PortalAssignments $assignments): RedirectResponse
    {
        $current = $this->own(RoleAssignment::class, $assignment);

        return $this->attempt("assignment.{$action}", function () use ($request, $current, $action, $assignments): string {
            match ($action) {
                'approve' => $assignments->approve($current),
                'reject' => $assignments->reject($current),
                'suspend' => $assignments->suspend($current),
                'resume' => $assignments->resume($current),
                'revoke' => $assignments->revoke($current),
                'review' => $assignments->review($current),
                'renew' => $assignments->renew($current, $request->boolean('confirmed')),
                default => abort(404),
            };

            return match ($action) {
                'approve' => 'Antrag genehmigt. Die Rolle gilt ab dem Beginn der Zuweisung.',
                'reject' => 'Antrag abgelehnt bzw. zurückgezogen.',
                'suspend' => 'Rolle ausgesetzt. Sie gibt ab sofort keine Rechte mehr.',
                'resume' => 'Aussetzung aufgehoben.',
                'revoke' => 'Rolle entzogen.',
                'renew' => $this->renewed($current->refresh()),
                default => 'Überprüfung bestätigt.',
            };
        });
    }

    private function renewed(RoleAssignment $a): string
    {
        $until = (string) PortalDates::lastDay($a->valid_until);
        PortalMail::transitionRenewed($this->context->organization(), $a->account, $this->roles->label($a->function_role, $this->context->organizationId()), $until);

        return 'Erneuert bis '.date('d.m.Y', (int) strtotime($until)).'.';
    }

    /** Offene Anträge: Rollen und Änderungen der Zuordnung. */
    public function requests(RoleAssignments $assignments): Response
    {
        $id = $this->context->organizationId();
        $me = $this->context->account()->id;
        $modules = $this->roles->modules();
        $open = RoleAssignment::query()->where('organization_id', $id)->where('state', RoleAssignment::REQUESTED)->with(['account', 'sendingOrganization'])->orderBy('created_at')->get();
        $members = $this->members($open->pluck('account_id')->all());

        return Inertia::render('school/requests', [
            'requests' => $open->map(fn (RoleAssignment $a): array => [...$this->assignment($a), 'person' => self::name($a->account), 'membership' => $members[$a->account_id] ?? null,
                'transition' => isset($a->scopes['transition']), 'sending' => $a->sendingOrganization?->name, 'requested_at' => PortalDates::show($a->created_at), 'blocked' => $a->requested_by === $me ? ($a->function_role === 'org_admin' && ! $assignments->hasApprover($a) ? 'nobody' : 'own') : ($a->account_id === $me ? 'self' : null),
                'effects' => $this->roles->effects($a->function_role, $id)])->all(),
            'configurations' => AccessConfiguration::query()->where('organization_id', $id)->where('state', AccessConfiguration::SUBMITTED)->with('module')->orderBy('created_at')->get()
                ->map(fn (AccessConfiguration $c): array => ['id' => $c->id, 'module' => $c->module->module_key, 'name' => $modules[$c->module->module_key] ?? $c->module->module_key,
                    'version' => $c->version, 'requested_by' => $this->actor($c->requested_by), 'own' => $c->requested_by === $me])->all(),
        ]);
    }

    public function reviews(AssignmentReview $review, TransitionGuests $guests, RoleAssignments $assignments): Response
    {
        $id = $this->context->organizationId();
        $due = collect($review->due($id))->each(fn (RoleAssignment $a) => $a->loadMissing('account'));
        $members = $this->members($due->pluck('account_id')->all());
        $cycle = AssignmentReview::cycle();

        return Inertia::render('school/reviews', [
            'due' => $due->map(fn (RoleAssignment $a): array => [...$this->assignment($a), 'person' => self::name($a->account), 'membership' => $members[$a->account_id] ?? null,
                'self' => $a->account_id === $this->context->account()->id])->sortBy('person')->values()->all(),
            'members' => MembershipTerms::due($id)->with('account')->get()->map(fn (Membership $m): array => ['id' => $m->id, 'person' => self::name($m->account), 'login' => self::login($m->account),
                'until' => PortalDates::lastDay($m->valid_until), 'self' => $m->account_id === $this->context->account()->id])->sortBy('person')->values()->all(),
            'guests' => array_map(fn (RoleAssignment $a): array => [...$this->guest($a), 'renew' => $this->renewable($a, $assignments)], [...$guests->open($id), ...$guests->unboundMembers($id)]),
            'deadline' => PortalDates::lastDay($cycle->deadline),
        ]);
    }

    /**
     * Ohne Bindung an eine abgebende Schule (UT17): letzter Tag nach einer Erneuerung heute; null, wenn sie nichts verlängert.
     *
     * @return array{until: string, lead: bool}|null
     */
    private function renewable(RoleAssignment $a, RoleAssignments $assignments): ?array
    {
        $end = $a->state === RoleAssignment::ACTIVE ? $assignments->renewableUntil($a) : null;

        return $end === null || $end <= $a->valid_until ? null : ['until' => (string) PortalDates::lastDay($end), 'lead' => $a->function_role === TransitionTransfers::LEAD];
    }

    /**
     * Zuweisung im Übertritt ohne Zugehörigkeit (#37, UT12): nur Name, Rolle, Geltungsbereich, Ende und abgebende Schule, nie
     * Anmeldeweg, Adresse oder andere Schulen der Person.
     *
     * @return array<string, mixed>
     */
    private function guest(RoleAssignment $a): array
    {
        $all = $this->assignment($a);

        return [...array_intersect_key($all, array_flip(['id', 'label', 'state', 'scope', 'from', 'until', 'future', 'expired'])), 'person' => self::name($a->account),
            // dasselbe Kennzeichen wie in der Erinnerung der Registry (UT17)
            'mark' => $a->unbound_confirmed_at === null ? null : TransitionTransfers::markOf($a), 'sending' => $a->sendingOrganization?->name, 'self' => $a->account_id === $this->context->account()->id];
    }

    /**
     * @param  array<int, mixed>  $accounts
     * @return array<string, string> Konto → bestätigte Zugehörigkeit der eigenen Organisation
     */
    private function members(array $accounts): array
    {
        /** @var array<string, string> */
        return Membership::query()->where('organization_id', $this->context->organizationId())->where('status', Membership::CONFIRMED)->whereIn('account_id', $accounts)->pluck('id', 'account_id')->all();
    }

    /** Alle Rollen mit den Rechten je Modul, dazu wie viele Personen sie haben. */
    public function roles(): Response
    {
        $id = $this->context->organizationId();
        $holders = RoleAssignment::query()->where('organization_id', $id)->where('state', RoleAssignment::ACTIVE)->where('valid_from', '<=', now())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->selectRaw('function_role, count(distinct account_id) as n')->groupBy('function_role')->pluck('n', 'function_role');
        $own = $this->roles->own($id);

        return Inertia::render('school/roles', [
            'roles' => array_map(fn (array $o): array => [...$o, 'custom' => isset($own[$o['key']]), 'holders' => (int) ($holders[$o['key']] ?? 0), 'effects' => $this->roles->effects($o['key'], $id),
                'administration' => AccessAdministration::rights($o['key']) !== []], $this->roles->options($id)),
            'archived' => array_values(array_map(fn ($r): string => $r->name, array_filter($own, fn ($r): bool => $r->archived_at !== null))),
            'parents' => array_values(array_map(fn (array $o): array => ['value' => $o['key'], 'label' => $o['label'], 'area' => $o['area']],
                array_filter($this->roles->options($id), fn (array $o): bool => $o['key'] !== 'org_admin'))),
            'parentOf' => array_map(fn ($r): string => $this->roles->label($r->parent, $id), $own),
        ]);
    }
}
