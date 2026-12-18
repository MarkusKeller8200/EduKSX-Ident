<?php

namespace App\Access;

use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRules;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Vergabe von Funktionsrollen in Ident (#36, Etappe 3; Rollenkonzept «Zuweisung und Zugang», «Rechte der
 * Rechteverwaltung», «Funktionstrennung»). Die reinen Regeln kommen aus dem Baustein des Core (`AssignmentRules`,
 * R44): gleiche Eingaben, gleiche Entscheidung wie im lokalen Betrieb.
 *
 * Bis die gemeinsame Oberfläche (Etappe 10, E55) da ist, vergibt der Plattformbetrieb über Befehle, und zwar nur auf
 * schriftlichen Auftrag der Schule (HI12, Auflage A6): Jeder Schritt nennt die Auftragsreferenz, das Kürzel der
 * Betreiberperson und die Konten, die beantragt bzw. genehmigt haben. Ob diese Konten dazu befugt sind (R26), belegt
 * der schriftliche Auftrag; technisch geprüft wird es mit der Oberfläche.
 *
 * Regeln hier zusätzlich zum Core:
 *
 * - Konto und handelnde Konten haben eine bestätigte Zugehörigkeit zur Zielorganisation (I14).
 * - Geltungsbereiche `pupil` und `relation` sind bis zur Herkunftsabfrage (T5) gesperrt (Auflage A1); der
 *   organisationsweite Bereich nennt genau die Zielorganisation.
 * - Sensibel (E37, E43) ist eine Zuweisung, wenn sie in irgendeinem Modul mit freigegebenem Manifest ein Recht mit
 *   `sensitive` oder `approval` gibt. Dazu immer mit zweiter Person: Rechte `access.audit.hold` (HI4) und
 *   `*.restrict_processing` (EA1); beide nie für `org_admin` und `ict.system_admin` (Auflage A7).
 * - Ohne Genehmigung wird eine Zuweisung nie wirksam und steht nie im Token (E67).
 * - Der letzte wirksame `org_admin` ist sperrbar, aber nicht entziehbar (E37, E69).
 * - Sperren und Entzüge gehen sofort an den Sperrstand der betroffenen Module (E52, {@see AccessChanges}).
 */
final class RoleAssignments
{
    /** Rechte, deren Vergabe immer eine zweite Person braucht (HI4, EA1). */
    public const HOLD_ABILITY = 'access.audit.hold';

    /** Rollen, die diese Rechte nie erhalten (Auflage A7, EA1). */
    public const NEVER_FOR_SPECIAL = ['org_admin', 'ict.system_admin'];

    public function __construct(private readonly AccessRegister $register, private readonly AccessChanges $changes) {}

    /**
     * Zuweisung beantragen. Ohne Bedarf an einer zweiten Person ist sie sofort wirksam, sonst bleibt sie ein Antrag.
     *
     * @param  array<string, string>  $scopes  Typ → ID
     */
    public function request(Organization $organization, Account $account, string $role, array $scopes,
        DateTimeImmutable $from, ?DateTimeImmutable $until, ?string $basis, Account $requestedBy, string $order, string $operator): RoleAssignment
    {
        $this->assertMember($organization, $account, 'Das Konto');
        $this->assertMember($organization, $requestedBy, 'Das antragstellende Konto');
        $scopes = $this->scopes($organization, $scopes);
        $draft = new RoleAssignment([
            'organization_id' => $organization->id, 'account_id' => $account->id, 'function_role' => $role,
            'scopes' => $scopes, 'valid_from' => $from, 'valid_until' => $until, 'basis' => $basis,
        ]);
        $core = $draft->toCore();
        $this->fail([...AssignmentRules::problems($core), ...AssignmentRules::combinationProblems($core, $this->heldRoles($account, $organization))]);
        $special = $this->special($role);
        if ($special && in_array($role, self::NEVER_FOR_SPECIAL, true)) {
            $this->fail(['Das Recht für den Halt bzw. die eingeschränkte Bearbeitung erhalten «org_admin» und «ict.system_admin» nie (A7, EA1).']);
        }
        $needsSecond = $special || AssignmentRules::grantProblems($core, (string) $requestedBy->id, null, $this->sensitive($role)) !== [];
        $now = Carbon::now();

        return DB::transaction(function () use ($draft, $needsSecond, $requestedBy, $order, $operator, $now) {
            $draft->forceFill([
                'state' => $needsSecond ? RoleAssignment::REQUESTED : RoleAssignment::ACTIVE,
                'requested_by' => $requestedBy->id,
                'decided_at' => $needsSecond ? null : $now,
                'order_reference' => $order,
                'operator' => $operator,
            ])->save();

            return $draft;
        });
    }

    /** Antrag durch eine unabhängige zweite Person genehmigen (R32, E26, E36). */
    public function approve(RoleAssignment $assignment, Account $approver, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::REQUESTED]);
        $organization = $assignment->organization;
        $this->assertMember($organization, $approver, 'Das genehmigende Konto');
        $core = $assignment->toCore();
        $this->fail([
            ...AssignmentRules::grantProblems($core, (string) $assignment->requested_by, (string) $approver->id, true),
            ...($assignment->requested_by === null ? ['Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden (F57).'] : []),
            ...AssignmentRules::problems($core),
            ...AssignmentRules::combinationProblems($core, $this->heldRoles($assignment->account, $organization, $assignment->id)),
        ]);

        return DB::transaction(function () use ($assignment, $approver, $order, $operator) {
            $assignment->forceFill(['state' => RoleAssignment::ACTIVE, 'approved_by' => $approver->id, 'decided_at' => Carbon::now(),
                'order_reference' => $order, 'operator' => $operator])->save();

            return $assignment;
        });
    }

    public function reject(RoleAssignment $assignment, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::REQUESTED]);

        return DB::transaction(function () use ($assignment, $order, $operator) {
            $now = Carbon::now();
            $assignment->forceFill(['state' => RoleAssignment::REJECTED, 'decided_at' => $now, 'ended_at' => $now,
                'order_reference' => $order, 'operator' => $operator])->save();

            return $assignment;
        });
    }

    /** Sofort sperren (R37); wirkt über den Sperrstand ab Eingang der Meldung im Modul. */
    public function suspend(RoleAssignment $assignment, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::ACTIVE]);

        return $this->transition($assignment, RoleAssignment::SUSPENDED, 'locked', $order, $operator);
    }

    public function resume(RoleAssignment $assignment, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::SUSPENDED]);

        return $this->transition($assignment, RoleAssignment::ACTIVE, 'unlocked', $order, $operator);
    }

    /** Entziehen; der letzte wirksame Organisations-Admin bleibt (E37, E69: nur sperren). */
    public function revoke(RoleAssignment $assignment, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED]);
        if ($assignment->function_role === 'org_admin' && $assignment->state === RoleAssignment::ACTIVE
            && $this->effectiveQuery((string) $assignment->organization_id)->where('function_role', 'org_admin')->whereKeyNot($assignment->id)->doesntExist()) {
            $this->fail(['Der letzte Organisations-Admin lässt sich nicht entziehen, nur sperren (E37, E69).']);
        }

        return $this->transition($assignment, RoleAssignment::REVOKED, 'revoked', $order, $operator);
    }

    /**
     * Wirksame Zuweisungen eines Kontos in einer Organisation zum Zeitpunkt (genehmigt, nicht gesperrt, gültig).
     *
     * @return list<RoleAssignment>
     */
    public function effective(Account $account, string $organizationId, ?DateTimeImmutable $now = null): array
    {
        $now ??= Carbon::now()->toDateTimeImmutable();

        return array_values($this->effectiveQuery($organizationId, $now)->where('account_id', $account->id)
            ->orderBy('id')->get()->all());
    }

    /**
     * Module, in denen die Zuweisung Modulrollen gibt (nach den freigegebenen Manifesten).
     *
     * @return list<string>
     */
    public function modulesOf(RoleAssignment $assignment): array
    {
        $out = [];
        foreach ($this->register->all() as $module => $access) {
            $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
            foreach (CustomRole::sources($assignment->function_role, []) as $source) {
                if (($mapping[$source] ?? []) !== []) {
                    $out[] = $module;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Einträge des Claims für ein Modul aus den wirksamen Zuweisungen (dieselbe Auflösung wie lokal, R44).
     *
     * @param  array<string, mixed>  $access  freigegebenes Manifest des Moduls
     * @return list<array<string, mixed>>
     */
    public function entries(Account $account, string $organizationId, array $access, DateTimeImmutable $now): array
    {
        $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
        $entries = [];
        foreach ($this->effective($account, $organizationId, $now) as $assignment) {
            $entries = [...$entries, ...LocalClaim::entries(strtolower((string) $assignment->id), $assignment->toCore(), $mapping)];
        }

        return $entries;
    }

    /** Beendete und abgelehnte Zuweisungen nach der Frist löschen (Auflage A4, Core F38); gibt die Anzahl zurück. */
    public function purge(?Carbon $now = null): int
    {
        $limit = ($now ?? Carbon::now())->copy()->subYears(max(1, (int) config('ident.assignments.retention_years', 5)));
        $deleted = RoleAssignment::query()->whereNotNull('ended_at')->where('ended_at', '<', $limit)->delete();
        $deleted += RoleAssignment::query()->whereNull('ended_at')->whereNotNull('valid_until')->where('valid_until', '<', $limit)->delete();

        return $deleted;
    }

    /** @return Builder<RoleAssignment> */
    private function effectiveQuery(string $organizationId, ?DateTimeImmutable $now = null): Builder
    {
        $now = $now === null ? Carbon::now() : Carbon::instance($now);

        return RoleAssignment::query()->where('organization_id', strtolower($organizationId))->where('state', RoleAssignment::ACTIVE)
            ->where('valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now));
    }

    private function transition(RoleAssignment $assignment, string $state, string $effect, string $order, string $operator): RoleAssignment
    {
        return DB::transaction(function () use ($assignment, $state, $effect, $order, $operator) {
            $assignment->forceFill(['state' => $state, 'order_reference' => $order, 'operator' => $operator,
                'ended_at' => $state === RoleAssignment::REVOKED ? Carbon::now() : null])->save();
            $modules = $this->modulesOf($assignment);
            if ($modules !== []) {
                $this->changes->record((string) $assignment->organization_id, 'assignment', $effect, strtolower((string) $assignment->id), $modules);
            }

            return $assignment;
        });
    }

    /** Gibt die Rolle in einem Modul ein Recht mit `sensitive` oder `approval` (E37, E43)? */
    private function sensitive(string $role): bool
    {
        foreach ($this->register->all() as $access) {
            $probe = new Assignment('person', 'probe', '00000000-0000-7000-8000-000000000000', $role, [],
                ['organization' => '00000000-0000-7000-8000-000000000000'], new DateTimeImmutable('@0'));
            if (AssignmentRules::sensitive($probe, $access)) {
                return true;
            }
        }

        return false;
    }

    /** Gibt die Rolle `access.audit.hold` (Vorlage des Core oder Manifest) oder `*.restrict_processing` (HI4, EA1)? */
    private function special(string $role): bool
    {
        if (AccessAdministration::grants($role, self::HOLD_ABILITY)) {
            return true;   // Vorlage der Rechteverwaltung im Core (E27, E76): genauer Rollenschlüssel
        }
        foreach ($this->register->all() as $access) {
            $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
            $roles = is_array($access['roles'] ?? null) ? $access['roles'] : [];
            foreach (CustomRole::sources($role, []) as $source) {
                foreach ((array) ($mapping[$source] ?? []) as $moduleRole) {
                    foreach ((array) ($roles[$moduleRole] ?? []) as $ability) {
                        if ($ability === self::HOLD_ABILITY || (is_string($ability) && AccessManifest::restrictsProcessing($ability))) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $scopes
     * @return array<string, string>
     */
    private function scopes(Organization $organization, array $scopes): array
    {
        $out = [];
        foreach ($scopes as $type => $id) {
            $type = (string) $type;
            if (! ScopeTypes::has($type) || ! is_string($id) || preg_match('/^[^@\s]{1,255}$/', $id) !== 1) {
                $this->fail(["Geltungsbereich «{$type}» ist unbekannt oder ohne gültige ID."]);
            }
            if (! ScopeTypes::allowedInToken($type)) {
                $this->fail(["Geltungsbereich «{$type}» ist erst mit der Herkunftsabfrage zulässig (A1)."]);
            }
            if ($type === 'organization' && strtolower($id) !== strtolower((string) $organization->id)) {
                $this->fail(['Der organisationsweite Geltungsbereich nennt genau die Zielorganisation.']);
            }
            $out[$type] = $type === 'organization' ? strtolower($id) : $id;
        }
        if ($out === []) {
            $this->fail(['Mindestens ein Geltungsbereich ist nötig; organisationsweit ausdrücklich mit organization:<ID>.']);
        }
        ksort($out);

        return $out;
    }

    /** @return list<string> übrige wirksame Funktionsrollen des Kontos in der Organisation */
    private function heldRoles(Account $account, Organization $organization, ?string $except = null): array
    {
        $query = RoleAssignment::query()->where('account_id', $account->id)->where('organization_id', $organization->id)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED, RoleAssignment::REQUESTED]);
        if ($except !== null) {
            $query->whereKeyNot($except);
        }

        /** @var list<string> $roles */
        $roles = $query->pluck('function_role')->unique()->values()->all();

        return $roles;
    }

    private function assertMember(Organization $organization, Account $account, string $label): void
    {
        $confirmed = Membership::query()->where('account_id', $account->id)->where('organization_id', $organization->id)
            ->where('status', Membership::CONFIRMED)->exists();
        if (! $confirmed) {
            $this->fail(["{$label} hat keine bestätigte Zugehörigkeit zu dieser Organisation (I14)."]);
        }
    }

    /** @param  list<string>  $states */
    private function assertState(RoleAssignment $assignment, array $states): void
    {
        if (! in_array($assignment->state, $states, true)) {
            $this->fail(["Im Zustand «{$assignment->state}» ist dieser Schritt nicht möglich."]);
        }
    }

    /** @param  list<string>  $problems */
    private function fail(array $problems): void
    {
        if ($problems !== []) {
            throw new ProblemException(422, 'invalid_assignment', implode(' ', array_values(array_unique($problems))));
        }
    }
}
