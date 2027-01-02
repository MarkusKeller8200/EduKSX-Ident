<?php

namespace App\Http\Controllers\Portal;

use App\Access\AssignmentReview;
use App\Access\TransitionGuests;
use App\Membership\Memberships;
use App\Membership\MembershipTerms;
use App\Models\AccessConfiguration;
use App\Models\AccessProposal;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\MembershipRemoval;
use App\Models\RoleAssignment;
use App\Portal\PortalAssignments;
use App\Portal\PortalDates;
use App\Portal\PortalInvitations;
use App\Portal\PortalMail;
use App\Portal\PortalModuleRoles;
use App\Portal\PortalRoles;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Übersicht und Zugehörigkeiten der Schule (#150, VS7, VS9, VS10). */
final class PeopleController extends PortalController
{
    private const PER_PAGE = 50;

    /** Übersicht: nur Zahlen, keine Namen (MV2). */
    public function overview(AssignmentReview $review): Response
    {
        $id = $this->context->organizationId();
        $count = fn (string $status): int => Membership::query()->where('organization_id', $id)->where('status', $status)->count();
        $read = $this->context->can(AccessAdministration::ASSIGNMENTS_READ);
        $approve = $this->context->can(AccessAdministration::APPROVALS_REVIEW);

        return Inertia::render('school/overview', [
            'counts' => [
                'proposed' => $this->context->can(AccessAdministration::ASSIGNMENTS_CREATE) ? $count(Membership::PROPOSED) : null,
                'requests' => $approve ? RoleAssignment::query()->where('organization_id', $id)->where('state', RoleAssignment::REQUESTED)->count() : null,
                'removals' => $this->context->can(AccessAdministration::ASSIGNMENTS_REVOKE) ? (MembershipRemoval::query()->where('organization_id', $id)->where('state', MembershipRemoval::REQUESTED)->count() ?: null) : null,
                'configurations' => $approve ? AccessConfiguration::query()->where('organization_id', $id)->where('state', AccessConfiguration::SUBMITTED)->count() : null,
                'proposals' => $this->context->can(AccessAdministration::ASSIGNMENTS_CREATE) ? (AccessProposal::pending()->where('organization_id', $id)->count() ?: null) : null,
                'module_roles' => ($read || $approve) && PortalModuleRoles::used($id) ? PortalModuleRoles::open($id) : null,
                'reviews' => $this->context->can(AccessAdministration::REVIEWS_MANAGE) ? count($review->due($id)) + MembershipTerms::due($id)->count() : null,
                'members' => $read ? $count(Membership::CONFIRMED) : null,
                'invitations' => $this->context->can(AccessAdministration::ASSIGNMENTS_CREATE)
                    ? Invitation::query()->where('organization_id', $id)->where('state', Invitation::OPEN)->where('expires_at', '>', now())->count() : null,
            ],
            'admins' => $read ? $this->admins($id) : null,
        ]);
    }

    /** Wirksame Organisations-Admins mit nicht gesperrtem Konto; nur einer heisst: niemand kann genehmigen oder vertreten. */
    private function admins(string $organizationId): int
    {
        return RoleAssignment::query()->where('organization_id', $organizationId)->where('function_role', 'org_admin')->where('state', RoleAssignment::ACTIVE)
            ->where('valid_from', '<=', now())->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->whereNotIn('account_id', DB::table('account_locks')->select('account_id'))->distinct()->count('account_id');
    }

    public function index(Request $request): Response
    {
        $filter = $request->validate(['suche' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:confirmed,proposed,rejected'], 'rolle' => ['nullable', 'string', 'max:120']]);
        $id = $this->context->organizationId();
        $text = $request->isMethod('post') ? trim((string) ($filter['suche'] ?? '')) : '';   // ein Name in der Adresse gilt nicht
        $search = mb_strtolower($text);
        $role = (string) ($filter['rolle'] ?? '');
        $page = Membership::query()->where('memberships.organization_id', $id)->join('accounts', 'accounts.id', '=', 'memberships.account_id')
            ->when($filter['status'] ?? null, fn ($q, $status) => $q->where('memberships.status', $status), fn ($q) => $q->where('memberships.status', '!=', Membership::REJECTED))
            ->when($search !== '', fn ($q) => $q->whereRaw("lower(accounts.display_name) like ? escape '\\'", ['%'.addcslashes($search, '%_\\').'%']))
            ->when($role !== '', fn ($q) => $q->whereIn('memberships.account_id', $this->current($id)->where('function_role', $role)->select('account_id')))
            ->orderByRaw("case when memberships.status = 'proposed' then 0 else 1 end")->orderBy('accounts.display_name')->orderBy('memberships.id')
            ->select('memberships.*')->with('account')->paginate(self::PER_PAGE)->withQueryString();
        $assignments = $this->current($id)->whereIn('account_id', collect($page->items())->pluck('account_id'))->orderBy('created_at')->get()->groupBy('account_id');

        return Inertia::render('school/people', [
            'people' => array_map(fn (Membership $m): array => [...$this->person($m), 'roles' => ($assignments[$m->account_id] ?? collect())
                ->map(fn (RoleAssignment $a): array => ['label' => $this->roles->label($a->function_role, $id), 'state' => $a->state])->values()->all()], $page->items()),
            'pagination' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            'filter' => ['suche' => $text, 'status' => $filter['status'] ?? '', 'rolle' => $role],
            'roleOptions' => $this->current($id)->distinct()->pluck('function_role')->map(fn ($key): array => ['value' => (string) $key, 'label' => $this->roles->label((string) $key, $id)])
                ->sortBy('label')->values()->all(),
        ]);
    }

    public function show(string $membership, PortalModuleRoles $moduleRoles): Response
    {
        $id = $this->context->organizationId();
        $current = $this->own(Membership::class, $membership);
        $account = $current->account;
        // die Adresse nur, wenn der Name allein nicht reicht (VS10)
        $namesakes = Membership::query()->where('organization_id', $id)->where('account_id', '!=', $current->account_id)
            ->whereHas('account', fn ($q) => $q->where('display_name', $account?->display_name))->exists();
        $assignments = $this->visible($id)->where('organization_id', $id)->where('account_id', $current->account_id)->orderByDesc('created_at')->get();
        [$open, $past] = $assignments->partition(fn (RoleAssignment $a): bool => ! in_array($a->state, [RoleAssignment::REVOKED, RoleAssignment::REJECTED], true)
            && ($a->valid_until === null || $a->valid_until > now()));

        return Inertia::render('school/person', [
            'noted' => ($noted = PortalInvitations::noted($id, $current->account_id)?->noted_role) === null ? null : $this->roles->label($noted, $id),
            'person' => [...$this->person($current), 'address_match' => $current->status === Membership::PROPOSED && $current->source === 'invitation'
                ? Invitation::query()->where('organization_id', $id)->where('accepted_by', $current->account_id)->latest('decided_at')->value('address_match') : null,
                'email' => $namesakes ? $account?->email : null, 'suggested_admin' => $current->status === Membership::PROPOSED && $current->org_role === 'admin',
                'decided_by' => $current->decided_at === null ? null : ($current->getAttribute('decided_by') === null ? 'Betrieb' : $this->actor($current->getAttribute('decided_by'))),
                'decided_at' => PortalDates::show($current->decided_at)],
            'assignments' => $open->map(fn (RoleAssignment $a): array => [...$this->assignment($a), 'effects' => $this->roles->effects($a->function_role, $id)])->values()->all(),
            'past' => $past->take(20)->map(fn (RoleAssignment $a): array => [...$this->assignment($a), 'ended' => $a->ended_at === null ? PortalDates::lastDay($a->valid_until) : PortalDates::show($a->ended_at)])->values()->all(),
            'options' => $current->status === Membership::CONFIRMED && $this->context->can(AccessAdministration::ASSIGNMENTS_CREATE) && ! $this->isSelf($current) ? $this->roles->options($id) : [],
            'moduleRoles' => $moduleRoles->rows($this->actor(...), $current->account_id),
            'scopeLabels' => PortalRoles::scopeLabels(),
        ]);
    }

    public function confirm(Request $request, string $membership, Memberships $memberships, PortalAssignments $assignments): RedirectResponse
    {
        $current = $this->own(Membership::class, $membership);
        $data = $request->validate(['staff' => ['accepted'], 'admin' => ['boolean'], 'noted' => ['boolean']], ['staff.accepted' => 'Bitte bestätigen, dass die Person an der Schule arbeitet.']);

        return $this->attempt('member.confirm', function () use ($current, $memberships, $assignments, $data): string {
            $message = DB::transaction(function () use ($current, $memberships, $assignments, $data): string {
                if ($current->status === Membership::CONFIRMED) {
                    throw new ProblemException(409, 'already_confirmed', 'Diese Zugehörigkeit ist schon bestätigt.');
                }
                $again = $current->status === Membership::REJECTED;
                // immer als Mitglied: Die Admin-Rolle entsteht nur als Antrag mit zweiter Person (VS8)
                $memberships->confirm($current, $this->context->account(), [], 'member');
                $this->context->record($again ? 'member.readmitted' : 'member.confirmed', ['type' => 'membership', 'id' => (string) $current->id], ['account_id' => $current->account_id, 'staff_declared' => true]);
                $noted = $current->account !== null ? PortalInvitations::noted((string) $current->organization_id, $current->account_id) : null;
                $extra = '';
                if ($noted !== null && $noted->noted_role !== null && ($data['noted'] ?? false)) {
                    $assignment = $assignments->grant($current->account, ['role' => $noted->noted_role], ! $this->roles->isNotable($noted->noted_role, (string) $current->organization_id));
                    $extra = ' Die vorgemerkte Rolle ist '.($assignment->state === RoleAssignment::REQUESTED ? 'beantragt; eine zweite Person muss sie noch genehmigen.' : 'vergeben.');
                }
                $noted?->forceFill(['noted_role' => null])->save();   // entschieden, auch ohne Vergabe: Ein späteres Wiederaufnehmen bietet sie nicht mehr an
                if (($data['admin'] ?? false) && $current->account !== null) {
                    $assignments->grant($current->account, ['role' => 'org_admin']);

                    return 'Zugehörigkeit bestätigt. Die Admin-Rolle ist beantragt; eine zweite Person muss sie noch genehmigen.'.$extra;
                }

                return $extra === '' ? 'Zugehörigkeit bestätigt. Rollen vergeben Sie weiter unten.' : 'Zugehörigkeit bestätigt.'.$extra;
            });
            PortalMail::membership($this->context->organization(), $current->account, PortalMail::CONFIRMED);

            return $message;
        });
    }

    public function reject(string $membership, Memberships $memberships): RedirectResponse
    {
        $current = $this->own(Membership::class, $membership);

        $account = $current->account;

        return $this->attempt('member.reject', function () use ($current, $memberships, $account): string {
            DB::transaction(function () use ($current, $memberships): void {
                $memberships->discard($current, $this->context->account());
                $this->context->record('member.rejected', ['type' => 'membership', 'id' => (string) $current->id], ['account_id' => $current->account_id]);
            });

            PortalMail::membership($this->context->organization(), $account, PortalMail::REJECTED);

            return 'Vorschlag abgelehnt und gelöscht.';
        }, route('portal.people'));
    }

    /** In der Überprüfung bestätigen: Die befristete Zugehörigkeit gilt ein Schuljahr länger (#260, ZK9). */
    public function extend(string $membership, MembershipTerms $terms): RedirectResponse
    {
        $current = $this->own(Membership::class, $membership);

        return $this->attempt('member.extend', function () use ($current, $terms): string {
            $extended = $terms->extend($current, $this->context->account());
            $this->context->record('member.extended', ['type' => 'membership', 'id' => (string) $current->id], ['account_id' => $current->account_id, 'staff_declared' => true]);

            return 'Zugehörigkeit bestätigt, gültig bis '.Carbon::parse((string) PortalDates::lastDay($extended->valid_until))->format('d.m.Y').'.';
        });
    }

    public function revoke(string $membership, Memberships $memberships): RedirectResponse
    {
        $current = $this->own(Membership::class, $membership);

        return $this->attempt('member.revoke', function () use ($current, $memberships): string {
            DB::transaction(function () use ($current, $memberships): void {
                $memberships->revoke($current, $this->context->account());
                $this->context->record('member.revoked', ['type' => 'membership', 'id' => (string) $current->id], ['account_id' => $current->account_id]);
            });

            PortalMail::membership($this->context->organization(), $current->account, PortalMail::REVOKED);

            return 'Zugehörigkeit entzogen. Alle Rollen dieser Person an Ihrer Schule sind beendet.';
        });
    }

    /** @return Builder<RoleAssignment> */
    private function current(string $organizationId)
    {
        return $this->visible($organizationId)->where('organization_id', $organizationId)->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()));
    }

    /**
     * Zuweisungen, die diese Person unter den Personen der Schule sehen darf: einen einzelnen Schulwechsel nur, wer Rollen vergibt,
     * oder wen er betrifft (UT7).
     *
     * @return Builder<RoleAssignment>
     */
    private function visible(string $organizationId): Builder
    {
        $query = TransitionGuests::without(RoleAssignment::query(), $organizationId);

        return $this->context->can(AccessAdministration::ASSIGNMENTS_CREATE) ? $query : TransitionGuests::withoutCases($query, (string) $this->context->account()->id);
    }

    private function isSelf(Membership $membership): bool
    {
        return $membership->account_id === $this->context->account()->id;
    }

    /** @return array<string, mixed> */
    private function person(Membership $m): array
    {
        return ['id' => $m->id, 'name' => self::name($m->account), 'login' => self::login($m->account), 'status' => $m->status, 'source' => $m->source,
            'since' => PortalDates::show($m->status === Membership::PROPOSED ? $m->created_at : $m->since()), 'self' => $this->isSelf($m),
            'until' => $m->status === Membership::CONFIRMED && MembershipTerms::limited($m) ? PortalDates::lastDay($m->valid_until) : null];
    }
}
