<?php

namespace App\Membership;

use App\Access\RoleAssignments;
use App\Edulog\Attributes;
use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleRole;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Outbox\IdentEvents;
use App\Roles\ModuleRoleRules;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Zugehörigkeiten nach I7 und I14: Edulog erzeugt Vorschläge, bestätigt wird durch eine Person mit Rolle `admin` in
 * derselben Organisation (oder die Plattform); erst dann zählen Organisations- und Modulrollen.
 *
 * Historie (#13, DB-Standard A7): Änderungen an der Zugehörigkeit schreibt das Modell selbst (RecordsDataChanges),
 * die Modulrollen als ein Eintrag `module_roles` vorher/nachher an der Zugehörigkeit. Wer entschieden hat, steht als
 * `admin` mit Konto-ID bzw. `platform` (Entscheid der Plattform) in `actor_type`/`actor_id`.
 *
 * Rollen nur aus dem Steckbrief angeschlossener Module (#12). Ereignisse an die Module (#10) in derselben Transaktion:
 * `ident.membership.added`/`.removed` und `ident.role.changed` je Modul mit geänderten Rollen.
 */
final class Memberships
{
    public function __construct(private readonly ModuleRoleRules $rules, private readonly IdentEvents $events, private readonly RoleAssignments $assignments) {}

    /** Entspricht mindestens eine Edulog-Institution (`o`) einer aufgenommenen Organisation? (#82) */
    public function knowsInstitutionOf(Attributes $attributes): bool
    {
        foreach ($attributes->values('o') as $institution) {
            if (Organization::findByInstitution($institution) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vorschläge aus den Edulog-Institutionen (`o`, Name oder Kürzel). Bestehende Entscheide bleiben unverändert.
     *
     * @return list<Membership>
     */
    public function proposeFromEdulog(Account $account, Attributes $attributes): array
    {
        $out = [];
        foreach ($attributes->values('o') as $institution) {
            $organization = Organization::findByInstitution($institution);
            if ($organization === null) {
                continue;   // unbekannte Institution: kein Vorschlag (Aufnahme der Schule ist ein eigener Ablauf)
            }
            $out[] = Membership::query()->firstOrCreate(
                ['account_id' => $account->id, 'organization_id' => $organization->id],
                ['status' => Membership::PROPOSED, 'source' => 'edulog',
                    'org_role' => $attributes->suggestsAdmin() ? 'admin' : 'member'],
            );
        }

        return $out;
    }

    /**
     * Bestätigen und Modulrollen setzen. `$by` = null: Entscheid der Plattform (Super-Admin, DB-E6).
     *
     * @param  array<string, list<string>>  $moduleRoles  z. B. ['glossary' => ['reader']]
     */
    public function confirm(Membership $membership, ?Account $by, array $moduleRoles = [], ?string $orgRole = null): Membership
    {
        $this->assertMayDecide($membership, $by);
        $moduleRoles = $this->rules->validate($moduleRoles);

        return $this->decidedBy($by, fn () => DB::transaction(function () use ($membership, $by, $moduleRoles, $orgRole) {
            $this->holdDecision($membership, $by);
            $wasConfirmed = $membership->status === Membership::CONFIRMED;
            $wasAdmin = $wasConfirmed && $membership->org_role === 'admin';
            $membership->update([
                'confirmed_at' => $membership->confirmed_at ?? ($wasConfirmed ? $membership->decided_at : null) ?? now(),
                'admin_since' => ($orgRole ?? $membership->org_role) !== 'admin' ? null : ($wasAdmin ? $membership->admin_since ?? $membership->since() : now()),
                'status' => Membership::CONFIRMED,
                'org_role' => $orgRole ?? $membership->org_role,
                'decided_by' => $by?->id,
                'decided_at' => now(),
                'kept_at' => null,
                // aus einer Einladung über ein Schulkonto: bis Ende des Schuljahres, verlängert nur in der Überprüfung (#260, ZK9)
                'valid_until' => ! MembershipTerms::limited($membership) ? null : ($wasConfirmed && $membership->valid_until !== null ? $membership->valid_until : MembershipTerms::end()),
            ]);
            [$before, $after] = $this->replaceModuleRoles($membership, $moduleRoles);
            if (! $wasConfirmed) {
                $this->events->membership('added', $membership);
            }
            $this->events->rolesChanged($membership, $wasConfirmed ? $before : [], $after);

            return $membership->refresh();
        }));
    }

    /** Ende einer befristeten Zugehörigkeit setzen; die Bestätigung selbst bleibt, wie sie ist (#260). */
    public function setEnd(Membership $membership, Carbon $end, ?Account $by): void
    {
        $this->decidedBy($by, fn () => $membership->forceFill(['valid_until' => $end, 'kept_at' => null])->save());
    }

    /** Wirft, wenn dieses Konto die Zugehörigkeit nicht verwalten darf oder es die eigene ist. */
    public function assertAdminOf(Membership $membership, Account $by): void
    {
        $this->assertMayDecide($membership, $by);
    }

    /** Zuweisung, mit der diese Person die letzte Admin-Person oder die letzte genehmigende Stelle ist (E48); sonst null. */
    public function lastAuthorityOf(Membership $membership): ?RoleAssignment
    {
        return RoleAssignment::query()->where('organization_id', $membership->organization_id)->where('account_id', $membership->account_id)->where('state', RoleAssignment::ACTIVE)
            ->where('valid_from', '<=', now())->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))->orderBy('id')->get()
            ->first(fn (RoleAssignment $a): bool => $this->assignments->lastAuthority($a));
    }

    public function reject(Membership $membership, ?Account $by): Membership
    {
        $this->assertMayDecide($membership, $by);

        return $this->decidedBy($by, fn () => DB::transaction(function () use ($membership, $by) {
            $this->holdDecision($membership, $by);
            $wasConfirmed = $membership->status === Membership::CONFIRMED;
            $membership->update(['status' => Membership::REJECTED, 'decided_by' => $by?->id, 'decided_at' => now()]);
            [$before] = $this->replaceModuleRoles($membership, []);
            // Zuweisungen enden mit der Zugehörigkeit und gehen an den Sperrstand (#36, Auflage B4)
            $this->assignments->endMembership($membership->account_id, $membership->organization_id, $by === null ? 'platform' : 'org-admin', $wasConfirmed);
            if ($wasConfirmed) {
                $this->events->membership('removed', $membership);
                $this->events->rolesChanged($membership, $before, []);
            }

            return $membership;
        }));
    }

    /**
     * Bestätigte Zugehörigkeit entziehen (#11): Status «abgelehnt», Modulrollen weg; wirkt beim nächsten Token.
     * Ereignisse wie beim Ablehnen: `ident.membership.removed` und `ident.role.changed` mit leeren Rollen.
     */
    public function revoke(Membership $membership, ?Account $by): Membership
    {
        $this->assertConfirmed($membership, 'entzogen');

        return $this->reject($membership, $by);
    }

    /**
     * Modulrollen einer bestätigten Zugehörigkeit ersetzen (#11); wirkt beim nächsten Token, meldet
     * `ident.role.changed` je Modul mit geänderten Rollen.
     *
     * @param  array<string, list<string>>  $moduleRoles
     */
    public function setRoles(Membership $membership, ?Account $by, array $moduleRoles): Membership
    {
        $this->assertMayDecide($membership, $by);
        $this->assertConfirmed($membership, 'geändert');
        $moduleRoles = $this->rules->validate($moduleRoles);

        return $this->decidedBy($by, fn () => DB::transaction(function () use ($membership, $moduleRoles) {
            [$before, $after] = $this->replaceModuleRoles($membership, $moduleRoles);
            $this->events->rolesChanged($membership, $before, $after);

            return $membership->refresh();
        }));
    }

    private function assertConfirmed(Membership $membership, string $what): void
    {
        if ($membership->status !== Membership::CONFIRMED) {
            throw new ProblemException(409, 'membership_not_confirmed', "Nur bestätigte Zugehörigkeiten können {$what} werden.");
        }
    }

    /**
     * Modulrollen ersetzen und die Änderung als ein Eintrag in der Historie festhalten (nur wenn sich etwas ändert).
     * Die Rollen sind schon geprüft (#12); nichts wird umgeschrieben.
     *
     * @param  array<string, list<string>>  $moduleRoles
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>} vorher, nachher
     */
    private function replaceModuleRoles(Membership $membership, array $moduleRoles): array
    {
        $before = self::roleMap(array_values($membership->moduleRoles()->get(['module', 'role'])->map(
            fn (ModuleRole $r) => [(string) $r->module, (string) $r->role])->all()));
        $pairs = [];
        foreach ($moduleRoles as $module => $roles) {
            foreach ($roles as $role) {
                $pairs[] = [(string) $module, $role];
            }
        }
        $after = self::roleMap($pairs);

        // unveränderte Rollen bleiben stehen: Ihr Beginn zählt für die Frist der Passkey-Pflicht (#118)
        foreach ($membership->moduleRoles()->get() as $current) {
            if (! in_array((string) $current->role, $after[(string) $current->module] ?? [], true)) {
                $current->delete();
            }
        }
        foreach ($after as $module => $roles) {
            foreach (array_diff($roles, $before[$module] ?? []) as $role) {
                $membership->moduleRoles()->create(['module' => $module, 'role' => $role]);
            }
        }
        if ($before !== $after) {
            DataChanges::write('memberships', (string) $membership->getKey(), 'updated',
                DataClasses::filterChanges('memberships', ['module_roles' => ['old' => $before, 'new' => $after]]),
                (string) $membership->organization_id);
        }

        return [$before, $after];
    }

    /**
     * Sortierte Form für Vergleich und Historie, z. B. ['glossary' => ['editor', 'reader']].
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array<string, list<string>>
     */
    private static function roleMap(array $pairs): array
    {
        $map = [];
        foreach ($pairs as [$module, $role]) {
            $map[$module][] = $role;
        }
        ksort($map);
        foreach ($map as $module => $roles) {
            $roles = array_values(array_unique($roles));
            sort($roles);
            $map[$module] = $roles;
        }

        return $map;
    }

    /**
     * Wer entscheidet, steht in der Historie: Organisations-Admin mit Konto-ID oder die Plattform (Super-Admin, DB-E6).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function decidedBy(?Account $by, Closure $callback): mixed
    {
        $actor = $by === null ? new Actor('platform') : new Actor('admin', (string) $by->getKey());
        DataChanges::resolveActorUsing(fn () => $actor);
        try {
            return $callback();
        } finally {
            DataChanges::resolveActorUsing(null);
        }
    }

    /** Zwei Admin-Personen, die sich gleichzeitig entziehen, kommen nacheinander dran; die zweite darf dann nicht mehr. */
    private function holdDecision(Membership $membership, ?Account $by): void
    {
        if ($by !== null) {
            Membership::query()->where('organization_id', $membership->organization_id)->whereIn('account_id', [$membership->account_id, $by->id])->orderBy('id')->lockForUpdate()->get();
            $this->assertMayDecide($membership, $by);
        }
    }

    private function assertMayDecide(Membership $membership, ?Account $by): void
    {
        if ($by === null) {
            return;
        }
        if ($by->id === $membership->account_id) {
            throw new ProblemException(403, 'self_confirmation', 'Die eigene Zugehörigkeit kann nicht selbst bestätigt werden.');
        }
        $own = Membership::query()->where('account_id', $by->id)->where('organization_id', $membership->organization_id)
            ->where('status', Membership::CONFIRMED)->first();
        // Admin über die Zugehörigkeit oder über eine wirksame Zuweisung `org_admin` (#103, #150)
        if ($own === null || ($own->org_role !== 'admin' && ! $this->holdsOrgAdmin($by, (string) $membership->organization_id))) {
            throw new ProblemException(403, 'not_organization_admin', 'Nur Admins der Organisation dürfen bestätigen.');
        }
    }

    public function holdsOrgAdmin(Account $account, string $organizationId): bool
    {
        foreach ($this->assignments->effective($account, $organizationId) as $assignment) {
            if ($assignment->function_role === 'org_admin' && array_keys($assignment->scopes) === ['organization']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Offenen Vorschlag ablehnen und mit seinen Angaben löschen (#150, VS7). Ein neuer Vorschlag entsteht erst bei der
     * nächsten Anmeldung über Edulog. Das Konto fällt nach der Frist weg, wenn es zu keiner Schule kommt.
     */
    public function discard(Membership $membership, Account $by): void
    {
        $this->assertMayDecide($membership, $by);
        $this->decidedBy($by, fn () => DB::transaction(function () use ($membership): void {
            $current = Membership::query()->whereKey($membership->id)->lockForUpdate()->first();
            if ($current === null || $current->status !== Membership::PROPOSED) {
                throw new ProblemException(409, 'membership_not_proposed', 'Dieser Vorschlag ist nicht mehr offen.');
            }
            $this->assignments->endMembership($current->account_id, $current->organization_id, 'portal', false);
            $current->delete();
            // ohne jede Zugehörigkeit beginnt die Frist bis zur Löschung des Kontos (VS7, I15)
            if (! Membership::query()->where('account_id', $current->account_id)->exists()) {
                Account::query()->whereKey($current->account_id)->whereNotNull('subject')->first()?->update(['unassigned_since' => now()]);
            }
        }));
    }

    /**
     * Rolle in der Organisation nach der wirksamen Zuweisung `org_admin` nachführen (#103): Das Portal vergibt `admin` nur
     * über diese Zuweisung (VS8). Ändert nichts, wenn beides schon übereinstimmt.
     */
    public function syncOrgRole(string $accountId, string $organizationId, ?Account $by): void
    {
        $membership = Membership::query()->where('account_id', $accountId)->where('organization_id', $organizationId)
            ->where('status', Membership::CONFIRMED)->first();
        $account = $membership?->account;
        if ($membership === null || $account === null) {
            return;
        }
        $role = $this->holdsOrgAdmin($account, $organizationId) ? 'admin' : 'member';
        if ($membership->org_role !== $role) {
            $this->decidedBy($by, fn () => $membership->update(['org_role' => $role, 'admin_since' => $role === 'admin' ? now() : null]));
        }
    }

    /**
     * Wo die alte Admin-Rolle der Zugehörigkeit und die wirksame Zuweisung `org_admin` nicht übereinstimmen (#103).
     *
     * @return list<array{organization_id: string, account_id: string, gap: 'role_only'|'assignment_only'}>
     */
    public function adminGaps(?string $organizationId = null): array
    {
        $now = now();
        $holders = RoleAssignment::query()->where('function_role', 'org_admin')->where('state', RoleAssignment::ACTIVE)->where('valid_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))->when($organizationId !== null, fn ($q) => $q->where('organization_id', $organizationId))
            ->get()->filter(fn (RoleAssignment $a): bool => array_keys($a->scopes) === ['organization'])->keyBy(fn (RoleAssignment $a): string => "{$a->organization_id}|{$a->account_id}");
        $out = [];
        foreach (Membership::query()->where('status', Membership::CONFIRMED)->when($organizationId !== null, fn ($q) => $q->where('organization_id', $organizationId))
            ->orderBy('organization_id')->orderBy('id')->lazy() as $m) {
            $holds = $holders->has("{$m->organization_id}|{$m->account_id}");
            if ($holds !== ($m->org_role === 'admin')) {
                $out[] = ['organization_id' => $m->organization_id, 'account_id' => $m->account_id, 'gap' => $holds ? 'assignment_only' : 'role_only'];
            }
        }

        return $out;
    }

    /**
     * Alle fünf Minuten: Beginn, Ablauf und automatische Sperre der Zuweisung `org_admin` in der Rolle der Organisation
     * nachführen (#150); im Portal löst sie keinen Schritt aus. Nur für Organisationen, die das Portal erhalten haben,
     * und nie für eine Admin-Rolle, die ohne Zuweisung oder erst nach deren Ende über einen Befehl entstanden ist (#103).
     *
     * @return int geänderte Zugehörigkeiten
     */
    public function reconcileOrgRoles(): int
    {
        $changed = 0;
        $assignments = RoleAssignment::query()->where('function_role', 'org_admin')->whereNotIn('state', [RoleAssignment::REQUESTED, RoleAssignment::REJECTED])
            ->whereIn('organization_id', Organization::query()->whereNotNull('privacy_notice_version')->select('id'))->get()
            ->groupBy(fn (RoleAssignment $a): string => $a->account_id.'|'.$a->organization_id);
        foreach ($assignments as $key => $own) {
            [$accountId, $organizationId] = explode('|', (string) $key);
            $changed += DB::transaction(function () use ($accountId, $organizationId, $own): int {
                $membership = Membership::query()->where('account_id', $accountId)->where('organization_id', $organizationId)
                    ->where('status', Membership::CONFIRMED)->lockForUpdate()->first();
                if ($membership === null) {
                    return 0;
                }
                $since = $membership->admin_since ?? $membership->since();
                $follows = $membership->org_role !== 'admin' || $own->contains(fn (RoleAssignment $a): bool => $a->state === RoleAssignment::SUSPENDED
                    || ($end = $a->ended_at ?? $a->valid_until) !== null && ($since === null || $end >= $since));
                $before = $membership->org_role;
                if ($follows) {
                    $this->syncOrgRole($accountId, $organizationId, null);
                }

                return $follows && $membership->refresh()->org_role !== $before ? 1 : 0;
            });
        }

        return $changed;
    }
}
