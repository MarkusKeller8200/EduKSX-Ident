<?php

namespace App\Http\Controllers\Portal;

use App\Access\FirstAdmin;
use App\Access\RoleAssignments;
use App\Audit\OperatorLog;
use App\Membership\Memberships;
use App\Models\Account;
use App\Models\FirstAdminRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\OrganizationAlias;
use App\Models\RoleAssignment;
use App\Outbox\IdentEvents;
use App\Portal\PortalDates;
use App\Portal\PortalInvitations;
use App\Portal\PortalMail;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Schulen im Betreiberbereich (#188): erfassen, umbenennen, Kürzel, Portal freischalten (VS16), erste Admin-Person und Bestätigung der zweiten durch die Schule (E54, E26). */
final class OperatorOrganizationsController extends PortalController
{
    public const CANTONS = ['AG', 'AI', 'AR', 'BE', 'BL', 'BS', 'FR', 'GE', 'GL', 'GR', 'JU', 'LU', 'NE', 'NW', 'OW', 'SG', 'SH', 'SO', 'SZ', 'TG', 'TI', 'UR', 'VD', 'VS', 'ZG', 'ZH'];

    private const CHANNELS = [GuestAccess::MAIL => 'E-Mail', GuestAccess::SMS => 'SMS', GuestAccess::LETTER => 'Brief', GuestAccess::IN_PERSON => 'Persönlich', GuestAccess::PHONE => 'Telefon'];

    public function index(): Response
    {
        $members = Membership::query()->where('status', Membership::CONFIRMED)->selectRaw('organization_id, count(*) as n')->groupBy('organization_id')->pluck('n', 'organization_id');
        $admins = $this->admins();

        return Inertia::render('operator/organizations', [
            'organizations' => Organization::query()->orderBy('name')->get()->map(fn (Organization $o): array => ['id' => $o->id, 'name' => $o->name, 'canton' => $o->canton,
                'enabled' => $o->portal_enabled_at !== null, 'members' => (int) ($members[$o->id] ?? 0), 'admins' => (int) ($admins[$o->id] ?? 0)])->all(),
            'cantons' => self::CANTONS,
        ]);
    }

    /** @return array<string, int> */
    private function admins(): array
    {
        return RoleAssignment::query()->where('function_role', 'org_admin')->where('state', RoleAssignment::ACTIVE)->where('valid_from', '<=', now())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))->whereNotIn('account_id', DB::table('account_locks')->select('account_id'))->selectRaw('organization_id, count(distinct account_id) as n')->groupBy('organization_id')->pluck('n', 'organization_id')->all();
    }

    public function store(Request $request, IdentEvents $events): RedirectResponse
    {
        $data = $this->names($request);
        $id = null;
        $response = $this->attempt('organization.create', function () use ($data, $events, &$id): string {
            DB::transaction(function () use ($data, $events, &$id): void {
                $this->assertFree($data['name']);
                $organization = Organization::query()->create(['name' => $data['name'], 'canton' => $data['canton'] ?? null, 'kind' => $data['kind'] ?? null]);
                $events->organization('created', $organization);
                $this->context->recordOperator('organization.created', (string) $organization->id);
                $id = $organization->id;
            });

            return 'Schule erfasst.';
        });

        return $id === null ? $response : $response->setTargetUrl(route('portal.operator.organization', $id));
    }

    public function show(string $organization): Response
    {
        $o = Organization::query()->with('aliases')->findOrFail($organization);

        return Inertia::render('operator/organization', [
            'organization' => ['id' => $o->id, 'name' => $o->name, 'canton' => $o->canton, 'kind' => $o->kind, 'listed' => $o->transition_listed_at !== null, 'enabled_at' => PortalDates::show($o->portal_enabled_at), 'notice_url' => $o->privacy_notice_url,
                'notice_version' => $o->privacy_notice_version, 'members' => Membership::query()->where('organization_id', $o->id)->where('status', Membership::CONFIRMED)->count(),
                'admins' => $this->admins()[$o->id] ?? 0, 'waiting' => $this->openRequest($o)?->assignment_id !== null || $this->waiting($o)->isNotEmpty()],
            'aliases' => $o->aliases->sortBy('alias')->map(fn (OrganizationAlias $a): array => ['id' => $a->id, 'alias' => $a->alias])->values()->all(),
            'cantons' => self::CANTONS,
        ]);
    }

    /** Der bisherige Name bleibt als weitere Schreibweise: Edulog meldet die Schule sonst nicht mehr richtig zu. */
    public function update(Request $request, string $organization, IdentEvents $events): RedirectResponse
    {
        $current = Organization::query()->findOrFail($organization);
        $data = $this->names($request);

        return $this->attempt('organization.update', function () use ($current, $data, $events): string {
            DB::transaction(function () use ($current, $data, $events): void {
                $this->assertFree($data['name'], $current);
                $old = $current->name;
                $kind = array_key_exists('kind', $data) ? $data['kind'] : $current->kind;
                // die Zustimmung galt der Schulgemeinde: Mit einer anderen Art endet sie und lebt nicht von selbst wieder auf (#244)
                $unlisted = $kind !== Organization::MUNICIPALITY && $current->transition_listed_at !== null;
                $current->update(['name' => $data['name'], 'canton' => $data['canton'] ?? null, 'kind' => $kind] + ($unlisted ? ['transition_listed_at' => null] : []));
                if (Organization::normalize($old) !== Organization::normalize($data['name'])) {
                    $current->addAlias($old);
                }
                $events->organization('updated', $current);
                $this->context->recordOperator('organization.updated', (string) $current->id);
                if ($unlisted) {
                    $this->context->recordOperator('organization.unlisted', (string) $current->id);
                }
            });

            return 'Angaben gespeichert.';
        });
    }

    public function addAlias(Request $request, string $organization, IdentEvents $events): RedirectResponse
    {
        $current = Organization::query()->findOrFail($organization);
        $alias = trim((string) $request->validate(['alias' => ['required', 'string', 'max:255']], ['alias.required' => 'Bitte eine Schreibweise angeben.'])['alias']);

        return $this->attempt('organization.alias', function () use ($current, $alias, $events): string {
            DB::transaction(function () use ($current, $alias, $events): void {
                $this->assertFree($alias, $current);
                $current->addAlias($alias);
                $events->organization('updated', $current);
                $this->context->recordOperator('organization.updated', (string) $current->id);
            });

            return 'Schreibweise erfasst.';
        });
    }

    public function removeAlias(string $organization, string $alias, IdentEvents $events): RedirectResponse
    {
        $current = Organization::query()->findOrFail($organization);
        $row = $current->aliases()->findOrFail($alias);

        return $this->attempt('organization.alias', function () use ($current, $row, $events): string {
            DB::transaction(function () use ($current, $row, $events): void {
                $row->delete();
                $events->organization('updated', $current);
                $this->context->recordOperator('organization.updated', (string) $current->id);
            });

            return 'Schreibweise entfernt.';
        });
    }

    /** Freischalten nur mit dem Datenschutzhinweis der Schule und deren Zustimmung als Referenz (VS16). */
    public function portal(Request $request, string $organization): RedirectResponse
    {
        $current = Organization::query()->findOrFail($organization);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'notice_url' => ['required_if:enabled,true', 'nullable', 'url:https', 'max:300'],
            'notice_version' => ['required_if:enabled,true', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/D'], 'order' => OperatorController::order()],
            [...OperatorController::ORDER_MESSAGES, 'notice_url.required_if' => 'Bitte die Adresse des Datenschutzhinweises angeben.', 'notice_url.url' => 'Bitte eine Adresse mit https:// angeben.',
                'notice_version.required_if' => 'Bitte die Fassung angeben, z. B. 2026-12.', 'notice_version.regex' => 'Nur Buchstaben, Ziffern, Punkt und Bindestrich, z. B. 2026-12.']);

        return $this->attempt('organization.portal', function () use ($current, $data): string {
            DB::transaction(function () use ($current, $data): void {
                $data['enabled'] ? $current->update(['portal_enabled_at' => $current->portal_enabled_at ?? now(), 'privacy_notice_url' => $data['notice_url'], 'privacy_notice_version' => $data['notice_version']])
                    : $current->update(['portal_enabled_at' => null]);
                $ended = $data['enabled'] ? [] : ['invitations_ended' => PortalInvitations::endAll($current)];
                $this->context->recordOperator($data['enabled'] ? 'portal_enabled' : 'portal_disabled', (string) $current->id, ['order' => $data['order'], 'notice_version' => $current->privacy_notice_version, ...$ended]);
            });

            return $data['enabled'] ? 'Das Portal ist für diese Schule freigeschaltet.' : 'Das Portal ist für diese Schule gesperrt. Offene Einladungen gelten nicht mehr.';
        });
    }

    public function firstAdmin(string $organization): Response
    {
        return $this->firstAdminPage(Organization::query()->findOrFail($organization), null);
    }

    /** Antwort ohne Weiterleitung: Link und Code erscheinen genau einmal und stehen nie in der Sitzung. */
    public function actFirstAdmin(Request $request, string $organization, FirstAdmin $first): Response|RedirectResponse
    {
        $current = Organization::query()->findOrFail($organization);
        $data = $request->validate(['action' => ['required', 'in:create,code,withdraw,invite,uninvite,confirm'], 'email' => ['required_if:action,invite', 'nullable', 'string', 'email:rfc', 'max:254'], 'membership_id' => ['required_if:action,confirm', 'nullable', 'uuid'], 'account_id' => ['required_if:action,create', 'nullable', 'uuid'], 'assignment_id' => ['nullable', 'uuid'], 'function' => ['required_if:action,create', 'nullable', 'string', 'max:100'],
            'channel' => ['required_if:action,create,code', 'nullable', 'in:'.implode(',', array_keys(self::CHANNELS))], 'order' => ['required_if:action,create,invite,confirm', 'nullable', ...array_slice(OperatorController::order(), 1)]],
            [...OperatorController::ORDER_MESSAGES, 'order.required_if' => 'Bitte die Referenz des Auftrags angeben.', 'account_id.required_if' => 'Bitte die Person wählen.', 'function.required_if' => 'Bitte die bestätigende Stelle angeben.',
                'email.required_if' => 'Bitte die E-Mail-Adresse angeben.', 'email.email' => 'Bitte eine gültige E-Mail-Adresse angeben.', 'membership_id.required_if' => 'Bitte die Person wählen.',
                'channel.required_if' => 'Bitte wählen, auf welchem Weg es zur Schule geht.']);
        if (in_array($data['action'], ['invite', 'uninvite', 'confirm'], true)) {
            return $this->firstPerson($current, $data);
        }
        $issued = null;
        $response = $this->attempt("first_admin.{$data['action']}", function () use ($data, $current, $first, &$issued): string {
            $operator = $this->context->operatorCode();
            if ($data['action'] === 'create') {
                $member = Membership::query()->where('organization_id', $current->id)->where('account_id', $data['account_id'])->with('account')->first();
                $account = $member?->account;
                if ($account === null) {
                    throw new ProblemException(422, 'unknown_account', 'Diese Person gehört nicht zur Schule.');
                }
                if ($account->id === $this->context->account()->id) {
                    throw new ProblemException(403, 'portal_own_account', 'Sich selbst können Sie nicht vorschlagen. Das übernimmt eine andere Person des Betriebs.');
                }
                // Antrag der einzigen Admin-Person (#188): Die Schule hat die Person schon gewählt, der Betrieb vermittelt nur
                $assignment = ($data['assignment_id'] ?? null) === null ? null
                    : RoleAssignment::query()->where('organization_id', $current->id)->where('account_id', $account->id)->whereKey($data['assignment_id'])->firstOrFail();
                if ($assignment?->requested_by === $this->context->account()->id) {
                    throw new ProblemException(403, 'portal_own_request', 'Den eigenen Antrag kann nur eine andere Person des Betriebs weitergeben.');
                }
                DB::transaction(function () use ($first, $current, $account, $assignment, $data, $operator, &$issued): void {
                    $rest = [(string) $data['function'], (string) $data['channel'], (string) $data['order'], $operator];
                    ['request' => $request, 'token' => $token] = $assignment === null ? $first->create($current, $account, ...$rest) : $first->createFor($assignment, ...$rest);
                    $this->context->recordOperator('first_admin.create', (string) $current->id, ['request_id' => $request->id, 'account_id' => $request->account_id, 'channel' => $data['channel'], 'order' => $data['order']]);
                    $issued = ['kind' => 'link', 'value' => route('first-admin').'#'.$token];
                });

                return '';
            }
            $open = $this->openRequest($current) ?? throw new ProblemException(409, 'no_request', 'Es ist kein Antrag offen.');
            if ($data['action'] === 'code') {
                $code = $first->code($open, (string) $data['channel'], $operator);
                $this->context->recordOperator('first_admin.code', (string) $current->id, ['request_id' => $open->id, 'channel' => $data['channel']]);
                $issued = ['kind' => 'code', 'value' => $code];

                return '';
            }
            $first->withdraw($open, $operator);

            return 'Link zurückgezogen. Er gilt nicht mehr.';
        });

        return $issued === null ? $response : $this->firstAdminPage($current, $issued);
    }

    /**
     * Erste Person einer Schule ohne Admin-Person: einladen und nach der Annahme als Mitglied bestätigen, im Auftrag der Schule.
     *
     * @param  array<string, mixed>  $data
     */
    private function firstPerson(Organization $current, array $data): Response|RedirectResponse
    {
        $issued = null;
        $confirmed = null;
        $response = $this->attempt("first_admin.{$data['action']}", function () use ($current, $data, &$issued, &$confirmed): string {
            $invitations = app(PortalInvitations::class);
            if ($data['action'] === 'invite') {
                $issued = ['kind' => 'invitation', 'value' => $invitations->inviteFirst($current, (string) $data['email'], (string) $data['order'])];

                return '';
            }
            if ($data['action'] === 'uninvite') {
                $invitations->withdrawFirst($current);

                return 'Einladung zurückgezogen. Der Link gilt nicht mehr.';
            }
            DB::transaction(function () use ($current, $data, &$confirmed): void {
                $organization = Organization::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();
                if ($organization->portal_enabled_at === null) {
                    throw new ProblemException(409, 'portal_closed', 'Bitte zuerst das Portal für diese Schule freischalten.');
                }
                if (app(RoleAssignments::class)->hasOrgAdmin($current)) {
                    throw new ProblemException(409, 'has_admin', 'Diese Schule hat eine Admin-Person. Sie bestätigt ihre Personen selbst.');
                }
                $membership = Membership::query()->where('organization_id', $current->id)->whereKey($data['membership_id'])->where('status', Membership::PROPOSED)->lockForUpdate()->first()
                    ?? throw new ProblemException(409, 'membership_not_proposed', 'Dieser Vorschlag ist nicht mehr offen.');
                if ($membership->account_id === $this->context->account()->id) {
                    throw new ProblemException(403, 'portal_own_account', 'Sich selbst können Sie nicht bestätigen. Das übernimmt eine andere Person des Betriebs.');
                }
                app(Memberships::class)->confirm($membership, null, [], 'member');
                $this->context->recordOperator('first_admin.member_confirmed', (string) $current->id, ['membership_id' => $membership->id, 'order' => $data['order']]);
                $confirmed = $membership->account;
            });
            PortalMail::membership($current, $confirmed, PortalMail::CONFIRMED);

            return 'Zugehörigkeit bestätigt. Jetzt können Sie die Bestätigung als Admin-Person vorbereiten.';
        });

        return $issued === null ? $response : $this->firstAdminPage($current, $issued);
    }

    /** @param  array{kind: string, value: string}|null  $issued */
    private function firstAdminPage(Organization $o, ?array $issued): Response
    {
        $open = $this->openRequest($o);
        $admins = $this->admins()[$o->id] ?? 0;
        // Namen der Schule nur, solange der Betrieb jemanden vorschlagen muss, und mit Eintrag bei der Schule (VS12)
        $choose = $open === null && $admins === 0;
        $invitation = PortalInvitations::first($o);
        $waiting = $open === null && $admins > 0 ? $this->waiting($o) : collect();
        if ($choose || $open !== null || $waiting->isNotEmpty()) {
            $this->context->recordOperator('first_admin.members_viewed', (string) $o->id);
        }

        return Inertia::render('operator/first-admin', [
            'organization' => ['id' => $o->id, 'name' => $o->name, 'admins' => $admins],
            'members' => ! $choose ? [] : Membership::query()->where('organization_id', $o->id)->where('status', Membership::CONFIRMED)->where('account_id', '!=', $this->context->account()->id)->with('account')->get()
                ->map(fn (Membership $m): array => ['value' => $m->account_id, 'label' => self::name($m->account)])->sortBy('label')->values()->all(),
            'proposals' => ! $choose ? [] : Membership::query()->where('organization_id', $o->id)->where('status', Membership::PROPOSED)->where('account_id', '!=', $this->context->account()->id)->with('account')->get()
                // Adresse nur bei Eingeladenen: Vorschläge aus Edulog können viele sein und haben einen geprüften Namen
                ->map(fn (Membership $m): array => ['id' => $m->id, 'person' => self::name($m->account), 'traits' => $m->source === 'invitation' && $m->account !== null ? FirstAdmin::traits($m->account, (string) $o->id) : 'Vorschlag aus Edulog'])->sortBy('person')->values()->all(),
            'invitation' => $choose && $invitation !== null ? ['email' => $invitation->email, 'expires_at' => PortalDates::show($invitation->expires_at)] : null,
            'enabled' => $o->portal_enabled_at !== null && $o->privacy_notice_version !== null,
            'waiting' => $waiting->map(fn (RoleAssignment $a): array => ['id' => $a->id, 'account_id' => $a->account_id, 'person' => self::name($a->account),
                'traits' => FirstAdmin::traits($a->account, (string) $o->id), 'involved' => app(RoleAssignments::class)->bodyInvolved($a), 'requested_at' => PortalDates::show($a->created_at),
                'requested_by' => $this->requester($a), 'own' => in_array($this->context->account()->id, [$a->account_id, $a->requested_by], true)])->values()->all(),
            'request' => $open === null ? null : ['person' => self::name($open->account), 'function' => $open->confirming_function, 'expires_at' => PortalDates::show($open->expires_at), 'operator' => $open->operator,
                'code_by_other' => FirstAdmin::codeByOther($open), 'own_link' => OperatorLog::same($this->context->operatorCode(), $open->operator)],
            'channels' => array_map(fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(self::CHANNELS), self::CHANNELS),
            'issued' => $issued,
        ]);
    }

    /** @return Collection<int, RoleAssignment> Anträge auf `org_admin`, die an der Schule niemand sonst genehmigen kann */
    private function waiting(Organization $o): Collection
    {
        return RoleAssignment::query()->where('organization_id', $o->id)->where('function_role', 'org_admin')->where('state', RoleAssignment::REQUESTED)
            ->with(['account', 'organization'])->orderBy('created_at')->get()->filter(fn (RoleAssignment $a): bool => app(RoleAssignments::class)->needsBody($a))->values();
    }

    private function requester(RoleAssignment $assignment): string
    {
        return self::name(Account::query()->find($assignment->requested_by));
    }

    private function openRequest(Organization $o): ?FirstAdminRequest
    {
        return FirstAdminRequest::pending()->where('organization_id', $o->id)->with('account')->first();
    }

    /** @return array{name: string, canton?: ?string, kind?: ?string} */
    private function names(Request $request): array
    {
        /** @var array{name: string, canton?: ?string} $data */
        $data = $request->validate(['name' => ['required', 'string', 'max:200', 'not_regex:/[@<>]/'], 'canton' => ['nullable', 'in:'.implode(',', self::CANTONS)],
            'kind' => ['nullable', 'in:'.Organization::MUNICIPALITY]], ['name.required' => 'Bitte den Namen der Schule angeben.', 'name.not_regex' => 'Der Name darf @, < und > nicht enthalten.']);

        return [...$data, 'name' => trim((string) preg_replace('/\s+/u', ' ', $data['name']))];
    }

    /** Name und Schreibweisen führen Anmeldungen aus Edulog zur Schule; jede darf nur einmal vorkommen. */
    private function assertFree(string $name, ?Organization $self = null): void
    {
        $other = Organization::findByInstitution($name);
        if ($other !== null && $other->id !== $self?->id) {
            throw new ProblemException(409, 'organization_exists', 'Diesen Namen oder diese Schreibweise hat schon eine andere Schule.');
        }
    }
}
