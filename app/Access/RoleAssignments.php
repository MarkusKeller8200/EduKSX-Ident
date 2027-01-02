<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Claims\AssignmentStart;
use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleAccessManifest;
use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRules;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\ReviewCycle;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 * - Konto und handelnde Konten haben eine bestätigte Zugehörigkeit zur Zielorganisation (I14). Ausnahme: Das Konto einer
 *   Rolle im Übertritt braucht keine ({@see TransitionGuests}, UT12).
 * - Geltungsbereiche `pupil` und `relation` bleiben gesperrt (Auflage A1): Sie stehen nie im Token (E45), und wie ein
 *   Eintrag auf sie verweist, legt `spec/v2/oidc-claims` noch nicht fest. Der organisationsweite Bereich nennt genau die Zielorganisation.
 * - Sensibel (E37, E43) ist eine Zuweisung, wenn sie in irgendeinem Modul mit freigegebenem Manifest ein Recht mit
 *   `sensitive` oder `approval` gibt. Dazu immer mit zweiter Person: Rechte `access.audit.hold` (HI4) und
 *   `*.restrict_processing` (EA1); beide nie für `org_admin` und `ict.system_admin` (Auflage A7).
 * - Ohne Genehmigung wird eine Zuweisung nie wirksam und steht nie im Token (E67).
 * - Der letzte wirksame `org_admin` ist sperrbar, aber nicht entziehbar (E37, E69).
 * - Eine Rolle im Übertritt gibt es nur zu einem gemeldeten, offenen Übertritt ({@see Transitions}, #37).
 * - Sperren und Entzüge gehen sofort an den Sperrstand der betroffenen Module (E52, {@see AccessChanges}).
 */
final class RoleAssignments
{
    /** Rechte, deren Vergabe immer eine zweite Person braucht (HI4, EA1). */
    public const HOLD_ABILITY = 'access.audit.hold';

    /** Rollen, die diese Rechte nie erhalten (Auflage A7, EA1). */
    public const NEVER_FOR_SPECIAL = ['org_admin', 'ict.system_admin'];

    /** Schulpräsidium: Vergabe immer mit zweiter Person, nie durch das begünstigte Konto (#95, P6, EA5). */
    public const PRESIDENT = 'board.president';

    /** Format einer Referenz (Auftrag, Grundlage): keine Namen, keine Gründe (A3, A6). */
    public const REFERENCE = '/^[A-Za-z0-9._\/-]{1,100}$/';

    /** Anträge ohne Entscheid verfallen nach so vielen Tagen (Hinweis H1). */
    public const REQUEST_DAYS = 90;

    /** Ohne Grund, der etwas über das Konto verriete (UT14, UT17) */
    public const NOT_RENEWABLE = 'Diese Zuweisung lässt sich nicht erneuern. Ist der Zugang weiterhin nötig, braucht es in der Registry eine neue Bestätigung.';

    private const NEVER_MESSAGE = 'Das Recht für den Halt bzw. die eingeschränkte Bearbeitung erhalten «org_admin» und «ict.system_admin» nie (A7, EA1).';

    public function __construct(private readonly OrganizationAccess $access, private readonly AccessChanges $changes, private readonly Staffing $staffing,
        private readonly AccessNotices $notices, private readonly Transitions $transitions) {}

    /**
     * Zuweisung beantragen. Ohne Bedarf an einer zweiten Person ist sie sofort wirksam, sonst bleibt sie ein Antrag.
     *
     * @param  array<string, string>  $scopes  Typ → ID
     * @param  ?SendingSchool  $sending  abgebende Schule, nur im Übertritt; Pflicht, wenn das Konto der Organisation nicht angehört (UT12)
     * @param  bool  $secondPerson  immer als Antrag, auch wenn die Regeln keine zweite Person verlangen (Portal, #151, VS8)
     */
    public function request(Organization $organization, Account $account, string $role, array $scopes,
        DateTimeImmutable $from, ?DateTimeImmutable $until, ?string $basis, Account $requestedBy, string $order, string $operator, bool $secondPerson = false, ?SendingSchool $sending = null): RoleAssignment
    {
        $this->assertMember($organization, $requestedBy, 'Das antragstellende Konto');
        if ($basis !== null && preg_match(self::REFERENCE, $basis) !== 1) {
            $this->refuse('Die Grundlage ist nur eine Referenz (1–100 Zeichen: Buchstaben, Ziffern, . _ / -), keine Namen oder Gründe (E49, A3).');
        }
        $scopes = $this->scopes($organization, $scopes);
        $draft = new RoleAssignment([
            'organization_id' => $organization->id, 'account_id' => $account->id, 'function_role' => $role,
            'scopes' => $scopes, 'valid_from' => $from, 'valid_until' => $until, 'basis' => $basis,
            'sending_organization_id' => $sending?->organization?->id,
        ]);

        return DB::transaction(function () use ($organization, $account, $draft, $role, $until, $requestedBy, $order, $operator, $secondPerson, $sending) {
            // erst sperren, dann bewerten: eine gleichzeitige Veröffentlichung der Zuordnung ändert, was sensibel ist
            $this->holdConfiguration();
            // ein gleichzeitiger Austritt wartet und beendet die neue Zuweisung, oder er wird hier gesehen
            Membership::query()->whereIn('organization_id', array_filter([$organization->id, $sending?->organization?->id]))
                ->where('account_id', $account->id)->orderBy('id')->lockForUpdate()->get();
            $this->assertHolder($organization, $account, $role, $sending);
            $this->assertRole($organization, $role);
            $this->fail($this->ruleProblems($draft, $account, $organization));
            $unbound = $sending !== null && $sending->organization === null;
            if ($unbound && $until > SendingSchool::unboundEnd()) {
                $this->refuse('Ohne Bindung an eine abgebende Schule gilt eine Zuweisung höchstens '.SendingSchool::UNBOUND_DAYS.' Tage ab der Bestätigung; danach lässt sie sich erneuern (UT17).');
            }
            $special = $this->special($role, (string) $organization->id);
            $parents = $this->access->roles((string) $organization->id);
            if ($special && OrganizationAccess::neverSpecial($role, $parents)) {
                $this->refuse(self::NEVER_MESSAGE);
            }
            $needsSecond = $secondPerson || $special || CustomRole::base($role, $parents) === self::PRESIDENT
                || AssignmentRules::grantProblems($draft->toCore(), (string) $requestedBy->id, null, $this->sensitive($role, (string) $organization->id)) !== [];
            $now = Carbon::now();
            $draft->forceFill([
                'state' => $needsSecond ? RoleAssignment::REQUESTED : RoleAssignment::ACTIVE,
                'requested_by' => $requestedBy->id,
                'decided_at' => $needsSecond ? null : $now,
                'unbound_confirmed_at' => $unbound ? $now : null,
                'order_reference' => $order,
                'operator' => $operator,
            ])->save();

            return $draft;
        });
    }

    /**
     * Braucht die Vergabe dieser Rolle im Portal eine zweite Person (#151, VS8)? Neben den Regeln oben auch jede Rolle mit
     * Rechten der Rechteverwaltung: `org_admin`, die Kontrollrollen und die übrigen Rollen der Vorlage.
     */
    public function needsSecondPerson(string $role, string $organizationId): bool
    {
        return AccessAdministration::rights($role) !== [] || $this->special($role, $organizationId) || $this->sensitive($role, $organizationId)
            || CustomRole::base($role, $this->access->roles($organizationId)) === self::PRESIDENT;
    }

    /** Antrag durch eine unabhängige zweite Person genehmigen (R32, E26, E36). */
    public function approve(RoleAssignment $assignment, Account $approver, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::REQUESTED]);

        return DB::transaction(function () use ($assignment, $approver, $order, $operator) {
            $this->holdConfiguration();
            // unter Sperre der Zugehörigkeiten prüfen: ein gleichzeitiger Entzug wartet bzw. wird gesehen
            Membership::query()->whereIn('organization_id', array_filter([$assignment->organization_id, $assignment->sending_organization_id]))
                ->whereIn('account_id', [$assignment->account_id, $approver->id])->orderBy('id')->lockForUpdate()->get();
            $organization = $assignment->organization;
            // seit dem Antrag kann das Konto die Organisation verlassen oder das Manifest sich geändert haben
            $this->assertHolder($organization, $assignment->account, $assignment->function_role,
                $assignment->sendingOrganization === null ? SendingSchool::notInIdent() : SendingSchool::in($assignment->sendingOrganization));
            $this->assertMember($organization, $approver, 'Das genehmigende Konto');
            $this->assertRole($organization, $assignment->function_role);
            if (OrganizationAccess::neverSpecial($assignment->function_role, $this->access->roles((string) $organization->id))
                && $this->special($assignment->function_role, (string) $organization->id)) {
                $this->refuse(self::NEVER_MESSAGE);
            }
            $this->fail([
                ...AssignmentRules::grantProblems($assignment->toCore(), (string) $assignment->requested_by, (string) $approver->id, true),
                ...($assignment->requested_by === null ? ['Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden (F57).'] : []),
                ...$this->ruleProblems($assignment, $assignment->account, $organization),
            ]);
            $assignment->forceFill(['state' => RoleAssignment::ACTIVE, 'approved_by' => $approver->id, 'decided_at' => Carbon::now(),
                'unbound_confirmed_at' => $assignment->unbound_confirmed_at === null ? null : Carbon::now(), 'ended_at' => null, 'order_reference' => $order, 'operator' => $operator])->save();
            if ($this->notifiable($assignment->function_role, (string) $assignment->organization_id)) {
                $this->notices->forAssignment($assignment, 'granted');   // Meldung an die Schule (#95, HI12, EA1)
            }

            return $assignment;
        });
    }

    /**
     * Antrag auf `org_admin` durch die vorgesetzte Stelle der Schule genehmigen (#188; Genehmigung nach E26 mit dem Verfahren
     * aus E54), nur wenn an der Schule niemand sonst genehmigen kann. Die Stelle hat kein Konto, darum bleibt `approved_by` leer.
     */
    public function approveByBody(RoleAssignment $assignment, string $order, string $operator): RoleAssignment
    {
        return DB::transaction(function () use ($assignment, $order, $operator): RoleAssignment {
            $this->holdConfiguration();
            Account::query()->whereKey($assignment->account_id)->sharedLock()->first();   // gegen eine gleichzeitige Kontosperre
            Membership::query()->where('organization_id', $assignment->organization_id)->where('account_id', $assignment->account_id)->lockForUpdate()->get();
            $current = RoleAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->assertNeedsBody($current);
            $current->forceFill(['state' => RoleAssignment::ACTIVE, 'decided_at' => Carbon::now(), 'ended_at' => null, 'order_reference' => $order, 'operator' => $operator])->save();

            return $current;
        });
    }

    /** Darf die vorgesetzte Stelle diesen Antrag bestätigen? */
    public function assertNeedsBody(RoleAssignment $assignment): void
    {
        $this->assertState($assignment, [RoleAssignment::REQUESTED]);
        if ($assignment->function_role !== 'org_admin' || $assignment->requested_by === null || $assignment->requested_by === $assignment->account_id) {
            $this->refuse('Die vorgesetzte Stelle bestätigt nur Anträge auf «org_admin», die eine andere Person der Schule gestellt hat.');
        }
        if ($assignment->valid_until !== null && $assignment->valid_until <= Carbon::now()) {
            $this->refuse('Der letzte Tag des Antrags ist vorbei; er muss neu gestellt werden.');
        }
        // übernommenes oder nicht mehr befugtes Konto: Sein Antrag zählt nicht mehr
        if (! $this->holdsRight((string) $assignment->organization_id, $assignment->requested_by, AccessAdministration::ASSIGNMENTS_CREATE)) {
            $this->refuse('Die beantragende Person verwaltet die Schule nicht mehr; der Antrag muss neu gestellt werden.');
        }
        if ($this->hasApprover($assignment)) {
            $this->refuse('An der Schule kann eine andere Person diesen Antrag genehmigen (E26).');
        }
        $this->assertMember($assignment->organization, $assignment->account, 'Das vorgesehene Konto');
        if (DB::table('account_locks')->where('account_id', $assignment->account_id)->exists()) {
            $this->refuse('Das vorgesehene Konto ist gesperrt.');
        }
        $this->fail($this->ruleProblems($assignment, $assignment->account, $assignment->organization));
    }

    public function needsBody(RoleAssignment $assignment): bool
    {
        try {
            $this->assertNeedsBody($assignment);
        } catch (ProblemException) {
            return false;
        }

        return true;
    }

    /** Hat die beantragende oder die begünstigte Person selbst das Schulpräsidium? Dann muss eine andere Stelle bestätigen. */
    public function bodyInvolved(RoleAssignment $assignment): bool
    {
        $parents = $this->access->roles((string) $assignment->organization_id);

        return RoleAssignment::query()->where('organization_id', $assignment->organization_id)->whereIn('account_id', array_filter([$assignment->account_id, $assignment->requested_by]))
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->get()
            ->contains(fn (RoleAssignment $a): bool => CustomRole::base($a->function_role, $parents) === self::PRESIDENT);
    }

    /** Hat das Konto ein Recht der Rechteverwaltung jetzt wirksam für die ganze Organisation? */
    public function holdsRight(string $organizationId, string $accountId, string $right): bool
    {
        return ! DB::table('account_locks')->where('account_id', $accountId)->exists()
            && Membership::query()->where('organization_id', $organizationId)->where('account_id', $accountId)->where('status', Membership::CONFIRMED)->exists()
            && $this->effectiveQuery($organizationId)->where('account_id', $accountId)->get()
                ->contains(fn (RoleAssignment $a): bool => array_keys($a->scopes) === ['organization'] && in_array($right, AccessAdministration::rights($a->function_role), true));
    }

    /** Gibt es an der Schule jemanden, der diesen Antrag genehmigen kann (E26), ausser der beantragenden und der begünstigten Person? */
    public function hasApprover(RoleAssignment $assignment): bool
    {
        return $this->effectiveQuery((string) $assignment->organization_id)->whereIn('function_role', ReviewCycle::APPROVING_ROLES)
            ->whereNotIn('account_id', array_filter([$assignment->account_id, $assignment->requested_by]))
            ->whereNotIn('account_id', DB::table('account_locks')->select('account_id'))->get()
            ->contains(fn (RoleAssignment $a): bool => array_keys($a->scopes) === ['organization']
                && in_array(AccessAdministration::APPROVALS_APPROVE, AccessAdministration::rights($a->function_role), true));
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

        // kontrolliert entsperrt heisst auch überprüft (E28): sonst sperrte der nächste Lauf sie wieder
        // unterbrochen: die Wartefrist der zweiten Person beginnt neu (#168, MX22)
        $assignment->forceFill(['resumed_at' => Carbon::now(), 'reviewed_at' => Carbon::now(), 'reviewed_by' => null, 'review_reported_at' => null]);

        return $this->transition($assignment, RoleAssignment::ACTIVE, 'unlocked', $order, $operator);
    }

    /**
     * Zum Schuljahreswechsel bestätigen (R9, E28; {@see AssignmentReview}): nie durch das begünstigte Konto. Eine
     * gesperrte Zuweisung bleibt gesperrt, bis sie jemand entsperrt.
     */
    public function review(RoleAssignment $assignment, Account $reviewer, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED]);
        $this->assertMember($assignment->organization, $reviewer, 'Das bestätigende Konto');
        if ($reviewer->id === $assignment->account_id) {
            $this->refuse('Die eigene Zuweisung bestätigt niemand selbst (R32).');
        }
        $assignment->forceFill(['reviewed_at' => Carbon::now(), 'reviewed_by' => $reviewer->id, 'review_reported_at' => null,
            'order_reference' => $order, 'operator' => $operator])->save();

        return $assignment;
    }

    /**
     * Zuweisung im Übertritt ohne Bindung erneuern (#244, UT17): dieselbe Zuweisung, wieder höchstens 90 Tage und nie länger als nach UT8.
     * Ohne neuen Einlösecode, denn das Konto ist schon bestätigt. Alle Regeln der Vergabe gelten nochmals. Dass die Person noch an der
     * abgebenden Schule arbeitet, bestätigt die handelnde Person; Ident kann es nicht prüfen.
     */
    public function renewUnbound(RoleAssignment $assignment, Account $by, string $order, string $operator): RoleAssignment
    {
        return DB::transaction(function () use ($assignment, $by, $order, $operator): RoleAssignment {
            $this->holdConfiguration();
            Membership::query()->where('organization_id', $assignment->organization_id)->whereIn('account_id', [$assignment->account_id, $by->id])->orderBy('id')->lockForUpdate()->get();
            $end = $this->renewableUntil($assignment);   // sperrt zuerst den Übertritt, gleiche Reihenfolge wie beim Abschluss
            $assignment = RoleAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $this->assertState($assignment, [RoleAssignment::ACTIVE]);
            if ($assignment->unbound_confirmed_at === null || $assignment->sending_organization_id !== null || $assignment->valid_until === null || $assignment->valid_until <= Carbon::now()) {
                $this->refuse('Erneuern lässt sich nur eine noch gültige Zuweisung im Übertritt ohne Bindung an eine abgebende Schule (UT17).');
            }
            if ($end === null || $end <= $assignment->valid_until) {
                $this->refuse('Die Zuweisung gilt schon so lange, wie es heute möglich ist.');
            }
            $organization = $assignment->organization;
            $this->assertMember($organization, $by, 'Das bestätigende Konto');
            if ($by->id === $assignment->account_id) {
                $this->refuse('Die eigene Zuweisung erneuert niemand selbst (R32).');
            }
            $assignment->forceFill(['valid_until' => $end, 'unbound_confirmed_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator]);
            try {
                if (DB::table('account_locks')->where('account_id', $assignment->account_id)->exists()) {
                    $this->refuse(self::NOT_RENEWABLE);
                }
                $this->assertHolder($organization, $assignment->account, $assignment->function_role, SendingSchool::notInIdent());
                $this->fail($this->ruleProblems($assignment, $assignment->account, $organization));
            } catch (ProblemException) {
                $this->refuse(self::NOT_RENEWABLE);
            }
            $assignment->save();

            return $assignment;
        });
    }

    /** Bis wann liesse sich diese Zuweisung heute erneuern? Null, wenn sie gebunden ist oder der Übertritt nicht mehr offen. */
    public function renewableUntil(RoleAssignment $assignment): ?DateTimeImmutable
    {
        $latest = $assignment->unbound_confirmed_at === null ? null : $this->transitions->openUntil((string) $assignment->organization_id, $assignment->scopes);

        return $latest === null ? null : min($latest, SendingSchool::unboundEnd());
    }

    /**
     * Letzter wirksamer Organisations-Admin oder letzte genehmigende Stelle der Organisation (E26, E37, E48)? Als Ersatz
     * zählt nur eine andere jetzt wirksame Zuweisung für die ganze Organisation an ein anderes, nicht gesperrtes Konto.
     */
    public function lastAuthority(RoleAssignment $assignment): bool
    {
        $role = $assignment->function_role;
        if (! in_array($role, ReviewCycle::APPROVING_ROLES, true)) {
            return false;
        }
        $others = $this->effectiveQuery((string) $assignment->organization_id)->whereIn('function_role', ReviewCycle::APPROVING_ROLES)
            ->where('account_id', '!=', $assignment->account_id)
            ->whereNotIn('account_id', DB::table('account_locks')->select('account_id'))->get()
            ->filter(fn (RoleAssignment $a) => array_keys($a->scopes) === ['organization']);

        return $others->isEmpty() || ($role === 'org_admin' && $others->doesntContain(fn (RoleAssignment $a) => $a->function_role === 'org_admin'));
    }

    /**
     * Entziehen. Der letzte Organisations-Admin bleibt (E37, E69: nur sperren); gezählt werden wirksame und gesperrte
     * Zuweisungen, geprüft unter Sperre aller `org_admin`-Zuweisungen der Organisation (zwei Instanzen).
     */
    public function revoke(RoleAssignment $assignment, string $order, string $operator): RoleAssignment
    {
        $this->assertState($assignment, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED]);

        return DB::transaction(function () use ($assignment, $order, $operator) {
            if ($assignment->function_role === 'org_admin') {
                $admins = RoleAssignment::query()->where('organization_id', $assignment->organization_id)->where('function_role', 'org_admin')
                    ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->orderBy('id')->lockForUpdate()->get();
                $assignment->refresh();
                $this->assertState($assignment, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED]);
                $now = Carbon::now();
                $others = $admins->filter(fn (RoleAssignment $a) => $a->id !== $assignment->id && $a->valid_from <= $now
                    && ($a->valid_until === null || $a->valid_until > $now));
                if ($others->isEmpty()) {
                    $this->refuse('Der letzte Organisations-Admin lässt sich nicht entziehen, nur sperren (E37, E69).');
                }
            }

            return $this->transition($assignment, RoleAssignment::REVOKED, 'revoked', $order, $operator);
        });
    }

    /**
     * Zugehörigkeit endet (entzogen oder abgelehnt; Auflage B4): alle Zuweisungen des Kontos in der Organisation enden
     * mit, Anträge werden abgelehnt. Gilt auch für den letzten Organisations-Admin, denn ohne Zugehörigkeit trägt die
     * Zuweisung nichts mehr (I14). Innerhalb der Transaktion des Aufrufers.
     *
     * Im Übertritt (#37, UT12) enden auch die Zuweisungen an anderen Schulen, für die diese Schule die abgebende ist. War die
     * Zugehörigkeit nie bestätigt (`$confirmed` = false), bleibt eine Rolle im Übertritt an dieser Schule bestehen: Sie hing nicht daran.
     */
    public function endMembership(string $accountId, string $organizationId, string $operator, bool $confirmed = true): int
    {
        app(ModuleRoleUpkeep::class)->holdSchool($organizationId);
        $ended = 0;
        $parents = $this->access->roles($organizationId);
        $open = RoleAssignment::query()->where('account_id', $accountId)
            ->where(fn (Builder $q) => $q->where('organization_id', $organizationId)->orWhere('sending_organization_id', $organizationId))
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($open as $assignment) {
            if (! $confirmed && $assignment->organization_id === $organizationId
                && Transitions::isRole(CustomRole::base($assignment->function_role, $parents) ?? $assignment->function_role)) {
                continue;
            }
            $this->endOne($assignment, 'membership-end', $operator);
            $ended++;
        }
        AccessProposals::endMembership($accountId, $organizationId);   // offene Vorschläge aus einem Modul (#159)
        app(ModuleRoleUpkeep::class)->endMembership($accountId, $organizationId);   // auch Rollen, die im Modul vergeben sind (#183, VM6)

        return $ended;
    }

    /** Zuweisung beenden, weil ihre Voraussetzung wegfällt: ein Antrag wird abgelehnt, alles andere entzogen. */
    public function endOne(RoleAssignment $assignment, string $order, string $operator): void
    {
        if ($assignment->state === RoleAssignment::REQUESTED) {
            $this->reject($assignment, $order, $operator);
        } else {
            $this->transition($assignment, RoleAssignment::REVOKED, 'revoked', $order, $operator);
        }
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
        foreach ($this->access->all((string) $assignment->organization_id) as $module => $access) {
            $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
            foreach (CustomRole::sources($assignment->function_role, CustomRole::of($access), CustomRole::cut($access)) as $source) {
                // die Zugangsrolle wird nie vererbt (#161)
                $given = $source === $assignment->function_role ? ($mapping[$source] ?? []) : array_diff((array) ($mapping[$source] ?? []), (array) ($access[AccessRole::KEY] ?? []));
                if ($given !== []) {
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
     * @param  ?DateTimeImmutable  $mappedSince  mit Tag des Beginns (#168), frühestens ab {@see OrganizationAccess::mappedSince()}; null = ohne
     * @param  list<RoleAssignment>|null  $only  nur diese wirksamen Zuweisungen ({@see TransitionGuests::of()}); null = alle
     * @return list<array<string, mixed>>
     */
    public function entries(Account $account, string $organizationId, array $access, DateTimeImmutable $now, ?DateTimeImmutable $mappedSince = null, ?array $only = null): array
    {
        $entries = [];
        foreach ($only ?? $this->effective($account, $organizationId, $now) as $assignment) {
            $start = $mappedSince === null ? [] : [AssignmentStart::KEY => AssignmentStart::day($assignment, $now, $mappedSince)];
            $entries = [...$entries, ...array_map(fn (array $entry): array => [...$entry, ...$start], $this->entriesOf($assignment, $access))];
        }

        return $entries;
    }

    /**
     * Einträge eines Moduls aus einer Zuweisung, ohne Prüfung von Zustand und Gültigkeit.
     *
     * @param  array<string, mixed>  $access  freigegebenes Manifest des Moduls
     * @param  array<string, true>|null  $excludedAccounts  schon bekannt aus {@see pupilsOrGuardians()}, sonst wird gefragt
     * @return list<array<string, mixed>>
     */
    public function entriesOf(RoleAssignment $assignment, array $access, ?array $excludedAccounts = null): array
    {
        $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];

        $entries = LocalClaim::entries(strtolower((string) $assignment->id), $assignment->toCore(), $mapping, CustomRole::of($access), CustomRole::cut($access));
        $accessRoles = (array) ($access[AccessRole::KEY] ?? []);
        $excluded = $excludedAccounts === null ? null : isset($excludedAccounts[$assignment->account_id]);

        return array_values(array_filter($entries, function (array $entry) use ($assignment, $accessRoles, &$excluded): bool {
            if (! in_array($entry['role'], $accessRoles, true)) {
                return true;
            }

            return $entry['inherited'] === false
                && ! ($excluded ??= $this->pupilsOrGuardians((string) $assignment->organization_id, [(string) $assignment->account_id]) !== []);
        }));
    }

    /**
     * Konten mit einer Zuweisung für das Modul in der Organisation (Bestandsabgleich, BA17). Gesperrte zählen mit: Eine
     * Sperre ändert den Status nicht, sie wirkt über den Sperrstand (MX13).
     *
     * @param  array<string, mixed>  $access  freigegebenes Manifest des Moduls für die Organisation
     * @param  list<string>  $accountIds
     * @return array<string, true>
     */
    public function assigned(string $organizationId, array $access, array $accountIds): array
    {
        $rows = $this->current(RoleAssignment::query()->where('organization_id', strtolower($organizationId))
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED]), Carbon::now())->whereIn('account_id', $accountIds)->get();
        $excluded = $rows->isEmpty() ? [] : $this->pupilsOrGuardians($organizationId, $accountIds);
        $out = [];
        foreach ($rows as $assignment) {
            if (! isset($out[$assignment->account_id]) && $this->entriesOf($assignment, $access, $excluded) !== []) {
                $out[$assignment->account_id] = true;
            }
        }

        return $out;
    }

    /**
     * Welche Konten führt Ident in dieser Organisation auch als Lernende oder Erziehungsberechtigte (GR2, GR7)? Es zählen
     * auch beantragte, gesperrte und künftige Zuweisungen und archivierte eigene Rollen: im Zweifel keine Zugangsrolle.
     *
     * @param  list<string>  $accountIds
     * @return array<string, true>
     */
    public function pupilsOrGuardians(string $organizationId, array $accountIds): array
    {
        /** @var array<string, string> $own */
        $own = OrganizationRole::query()->where('organization_id', strtolower($organizationId))->pluck('parent', 'role_key')->all();
        $rows = RoleAssignment::query()->where('organization_id', strtolower($organizationId))->whereIn('account_id', $accountIds)
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', Carbon::now()))->distinct()->get(['account_id', 'function_role']);
        $out = [];
        foreach ($rows as $row) {
            $role = $row->function_role;
            if (in_array(explode('.', CustomRole::base($role, $own) ?? $role)[0], AccessRole::EXCLUDED_AREAS, true)) {
                $out[$row->account_id] = true;
            }
        }

        return $out;
    }

    /** Führt Ident das Konto an irgendeiner Schule als Lernende oder Erziehungsberechtigte (OA4 c)? */
    public function isPupilOrGuardian(Account $account): bool
    {
        return $this->pupilsOrGuardiansAnywhere([(string) $account->id]) !== [];
    }

    /**
     * Wie {@see pupilsOrGuardians()}, über alle Schulen; die Anzahl Abfragen hängt nur von der Anzahl Schulen ab.
     *
     * @param  list<string>  $accountIds
     * @return array<string, true>
     */
    public function pupilsOrGuardiansAnywhere(array $accountIds): array
    {
        $out = [];
        foreach (RoleAssignment::query()->whereIn('account_id', $accountIds)->distinct()->pluck('organization_id') as $organizationId) {
            $out += $this->pupilsOrGuardians((string) $organizationId, $accountIds);
        }

        return $out;
    }

    /**
     * Anträge ohne Entscheid nach {@see REQUEST_DAYS} Tagen ablehnen (H1) und beendete bzw. abgelehnte Zuweisungen nach
     * der Frist löschen (Auflage A4, Core F38); gibt die Anzahl gelöschter zurück.
     */
    public function purge(?Carbon $now = null): int
    {
        $at = ($now ?? Carbon::now())->copy();
        $expired = RoleAssignment::query()->where('state', RoleAssignment::REQUESTED)->where('created_at', '<', $at->copy()->subDays(self::REQUEST_DAYS));
        foreach ($expired->clone()->select('organization_id')->distinct()->pluck('organization_id') as $organizationId) {
            $ids = $expired->clone()->where('organization_id', $organizationId)->pluck('id')->all();
            foreach (array_chunk($ids, 500) as $chunk) {
                // lock_version erhöhen: eine gleichzeitige Genehmigung scheitert an der optimistischen Sperre
                RoleAssignment::query()->whereKey($chunk)->where('state', RoleAssignment::REQUESTED)->incrementEach(['lock_version' => 1],
                    ['state' => RoleAssignment::REJECTED, 'decided_at' => $at, 'ended_at' => $at, 'operator' => 'planer', 'updated_at' => $at]);
                OperatorLog::record('planer', 'assignment.expired', (string) $organizationId, ['count' => count($chunk), 'assignment_ids' => $chunk]);
            }
        }
        // Austritt an der abgebenden Schule, den eine ältere Version nicht weitergegeben hat (#37, UT12): sonst lebte die Zuweisung wieder auf
        $orphaned = RoleAssignment::query()->whereNotNull('sending_organization_id')->whereNotExists(self::sendingMembership())
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED]);
        foreach ($orphaned->clone()->pluck('id') as $id) {
            DB::transaction(function () use ($orphaned, $id): void {
                $assignment = $orphaned->clone()->whereKey($id)->lockForUpdate()->first();
                if ($assignment !== null) {
                    $this->endOne($assignment, 'membership-end', 'planer');
                }
            });
        }
        // letzte Entsperrung: nur so lange, wie sie im Token zählt (#168)
        RoleAssignment::query()->where('resumed_at', '<', $at->copy()->subDays(AssignmentStart::MAX_DAYS + 1))->toBase()->update(['resumed_at' => null]);
        $limit = $at->copy()->subYears(max(1, (int) config('ident.assignments.retention_years', 5)));
        $deleted = RoleAssignment::query()->whereNotNull('ended_at')->where('ended_at', '<', $limit)->delete();
        $deleted += RoleAssignment::query()->whereNull('ended_at')->whereNotNull('valid_until')->where('valid_until', '<', $limit)->delete();

        return $deleted;
    }

    /** @return Builder<RoleAssignment> */
    private function effectiveQuery(string $organizationId, ?DateTimeImmutable $now = null): Builder
    {
        $now = $now === null ? Carbon::now() : Carbon::instance($now);

        return $this->current(RoleAssignment::query()->where('organization_id', strtolower($organizationId))->where('state', RoleAssignment::ACTIVE), $now);
    }

    /** Bestätigte Zugehörigkeit der Person zur abgebenden Schule der Zuweisung (#37, UT12). */
    private static function sendingMembership(): QueryBuilder
    {
        return Membership::query()->whereColumn('memberships.account_id', 'role_assignments.account_id')
            ->whereColumn('memberships.organization_id', 'role_assignments.sending_organization_id')->where('memberships.status', Membership::CONFIRMED)->toBase();
    }

    /**
     * Jetzt gültig, und im Übertritt gehört die Person noch zur abgebenden Schule: geprüft bei jeder Ausstellung (UT12), auch
     * wenn {@see endMembership()} die Zuweisung nicht beendet hat.
     *
     * @param  Builder<RoleAssignment>  $query
     * @return Builder<RoleAssignment>
     */
    public function current(Builder $query, Carbon $now): Builder
    {
        return $query->where('valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))
            ->where(fn (Builder $q) => $q->whereNull('sending_organization_id')->orWhereExists(self::sendingMembership()));
    }

    private function transition(RoleAssignment $assignment, string $state, string $effect, string $order, string $operator): RoleAssignment
    {
        return DB::transaction(function () use ($assignment, $state, $effect, $order, $operator) {
            $assignment->forceFill(['state' => $state, 'order_reference' => $order, 'operator' => $operator,
                'ended_at' => $state === RoleAssignment::REVOKED ? Carbon::now() : null])->save();
            if (in_array($state, [RoleAssignment::SUSPENDED, RoleAssignment::REVOKED], true)) {
                $this->staffing->recordLossOf($assignment);   // Entzug der letzten 30 Tage (#102, EA7)
            }
            if ($this->notifiable($assignment->function_role, (string) $assignment->organization_id)) {
                $this->notices->forAssignment($assignment, $state === RoleAssignment::ACTIVE ? 'granted' : 'withdrawn');   // #95, HI12
            }
            $modules = $this->modulesOf($assignment);
            foreach ($modules as $module) {
                // je Modul die Kennung, die dort im Token steht (#183); zuerst sperren, sonst wechselt sie zwischen Lesen und Festhalten
                $this->changes->hold(strtolower((string) $assignment->organization_id), $module);
                $this->changes->record((string) $assignment->organization_id, 'assignment', $effect, AssignmentTokenIds::of($assignment->id, $module), [$module]);
            }

            return $assignment;
        });
    }

    /** Gibt die Rolle in einem Modul ein Recht mit `sensitive` oder `approval` (E37, E43)? */
    private function sensitive(string $role, string $organizationId): bool
    {
        return $this->grants($role, $organizationId, AssignmentRules::sensitive(...));
    }

    /** Gibt die Rolle in einem Modul ein privilegiertes, besonders schützenswertes oder erweitertes Recht (MX9)? */
    public function privileged(string $role, string $organizationId): bool
    {
        return $this->grants($role, $organizationId, AssignmentRules::privileged(...));
    }

    /** @param  callable(Assignment, array<array-key, mixed>): bool  $rule */
    private function grants(string $role, string $organizationId, callable $rule): bool
    {
        $probe = new Assignment('person', 'probe', '00000000-0000-7000-8000-000000000000', $role, [],
            ['organization' => '00000000-0000-7000-8000-000000000000'], new DateTimeImmutable('@0'));
        foreach ($this->access->all($organizationId) as $access) {
            if ($rule($probe, $access)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rolle mit Halt- oder Einschränkungsrecht oder Schulpräsidium (#95, C5): Vergabe und Entzug ergeben einen
     * Meldeauftrag; beim Beantragen und Genehmigen zeigt der Befehl die übrigen Berechtigten.
     */
    public function notifiable(string $role, string $organizationId): bool
    {
        return CustomRole::base($role, $this->access->roles($organizationId)) === self::PRESIDENT || $this->special($role, $organizationId);
    }

    /**
     * Übrige Berechtigte der Organisation (wirksam, gesperrt, beantragt), in beide Richtungen auch das Schulpräsidium
     * (C5). Nur für die Ausgabe im Terminal der Betreiberperson (C6), nie ins Protokoll.
     *
     * @return list<RoleAssignment>
     */
    public function holders(string $organizationId, ?string $exceptAssignmentId = null): array
    {
        return array_values(RoleAssignment::query()->where('organization_id', strtolower($organizationId))
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED, RoleAssignment::REQUESTED])
            ->when($exceptAssignmentId !== null, fn ($q) => $q->whereKeyNot($exceptAssignmentId))
            ->orderBy('function_role')->orderBy('created_at')->get()
            ->filter(fn (RoleAssignment $a) => $this->notifiable($a->function_role, (string) $a->organization_id))->all());
    }

    /** Gibt die Rolle `access.audit.hold` (Vorlage des Core oder Manifest) oder `*.restrict_processing` (HI4, EA1)? */
    private function special(string $role, string $organizationId): bool
    {
        if (AccessAdministration::grants($role, self::HOLD_ABILITY)) {
            return true;   // Vorlage der Rechteverwaltung im Core (E27, E76): genauer Rollenschlüssel
        }
        foreach ($this->access->all($organizationId) as $access) {
            if (AccessRegister::grantsSpecial($access, $role)) {
                return true;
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
            if (! ScopeTypes::has($type) || ! is_string($id) || preg_match('/^[^@\s]{1,100}$/', $id) !== 1) {
                $this->refuse("Geltungsbereich «{$type}» ist unbekannt oder ohne gültige ID.");
            }
            if (! ScopeTypes::allowedInToken($type)) {
                $this->refuse("Geltungsbereich «{$type}» ist noch nicht zulässig: Das Token kann darauf noch nicht verweisen (A1, E45).");
            }
            if ($type === 'organization' && strtolower($id) !== strtolower((string) $organization->id)) {
                $this->refuse('Der organisationsweite Geltungsbereich nennt genau die Zielorganisation.');
            }
            $out[$type] = $type === 'organization' ? strtolower($id) : $id;
        }
        if ($out === []) {
            $this->refuse('Mindestens ein Geltungsbereich ist nötig; organisationsweit ausdrücklich mit organization:<ID>.');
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

    /**
     * Voraussetzungen für den ersten Organisations-Admin (E25, E48, E54): Die Organisation hat keinen wirksamen; das
     * Konto gehört bestätigt dazu, ist nicht gesperrt, und seine übrigen Rollen lassen die Rolle zu.
     */
    public function assertFirstAdmin(Organization $organization, Account $account): RoleAssignment
    {
        $id = strtolower((string) $organization->id);
        if ($this->hasOrgAdmin($organization)) {
            $this->refuse('Die Organisation hat einen wirksamen Organisations-Admin; weitere vergibt sie selbst (E54).');
        }
        $this->assertMember($organization, $account, 'Das vorgesehene Konto');
        if (DB::table('account_locks')->where('account_id', $account->id)->exists()) {
            $this->refuse('Das vorgesehene Konto ist gesperrt.');
        }
        $draft = new RoleAssignment(['organization_id' => $organization->id, 'account_id' => $account->id, 'function_role' => 'org_admin',
            'scopes' => ['organization' => $id], 'valid_from' => Carbon::now()]);
        $this->fail($this->ruleProblems($draft, $account, $organization));

        return $draft;
    }

    /** Hat die Organisation einen wirksamen, nicht gesperrten Organisations-Admin? */
    public function hasOrgAdmin(Organization $organization): bool
    {
        return $this->effectiveQuery(strtolower((string) $organization->id))->where('function_role', 'org_admin')
            ->whereNotIn('account_id', DB::table('account_locks')->select('account_id'))->exists();
    }

    /** Von der Schule bestätigten ersten Organisations-Admin wirksam setzen ({@see FirstAdmin::decide()}). */
    public function installFirstAdmin(Organization $organization, Account $account, string $order, string $operator): RoleAssignment
    {
        return DB::transaction(function () use ($organization, $account, $order, $operator): RoleAssignment {
            $this->holdConfiguration();
            Account::query()->whereKey($account->id)->sharedLock()->first();   // gegen eine gleichzeitige Kontosperre
            Membership::query()->where('organization_id', $organization->id)->where('account_id', $account->id)->lockForUpdate()->get();
            $draft = $this->assertFirstAdmin($organization, $account);
            $draft->forceFill(['state' => RoleAssignment::ACTIVE, 'decided_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator])->save();

            return $draft;
        });
    }

    /** Zuordnungen und Manifeste während der Vergabe festhalten; {@see AccessConfigurations} sperrt sie zum Ändern. */
    public function holdConfiguration(): void
    {
        ModuleAccessManifest::query()->orderBy('module_id')->orderBy('id')->sharedLock()->get(['id']);
    }

    /**
     * Regeln des Core für die Zuweisung und die Kombination mit den übrigen Rollen des Kontos; eine eigene Rolle der
     * Schule wird zusätzlich wie ihre Grundrolle geprüft (Enddatum, Funktionstrennung; R9, E47).
     *
     * @return list<string>
     */
    private function ruleProblems(RoleAssignment $assignment, Account $account, Organization $organization): array
    {
        $parents = $this->access->roles((string) $organization->id);
        $base = fn (string $role): string => CustomRole::base($role, $parents) ?? $role;
        $held = $this->heldRoles($account, $organization, $assignment->id);
        $asBase = $assignment->toCore($base($assignment->function_role));

        return [...AssignmentRules::problems($assignment->toCore()), ...AssignmentRules::combinationProblems($assignment->toCore(), $held),
            ...AssignmentRules::problems($asBase), ...AssignmentRules::combinationProblems($asBase, array_values(array_unique(array_map($base, $held)))),
            ...$this->transitions->problems((string) $organization->id, $base($assignment->function_role), $assignment->scopes, $assignment->valid_until?->toDateTimeImmutable())];
    }

    /** Eine eigene Rolle muss die Organisation führen (R4); gesperrt gegen ein gleichzeitiges Archivieren (R24). */
    private function assertRole(Organization $organization, string $role): void
    {
        if (! RoleCatalog::isCustomKey($role)) {
            return;
        }
        Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
        if (! array_key_exists($role, $this->access->roles((string) $organization->id))) {
            $this->refuse("Die eigene Rolle «{$role}» gibt es in dieser Organisation nicht (R4).");
        }
    }

    /** Wer eine Zuweisung erhält, gehört dazu (I14); im Übertritt genügt ein Konto von Mitarbeitenden einer abgebenden Schule (UT12). */
    private function assertHolder(Organization $organization, Account $account, string $role, ?SendingSchool $sending): void
    {
        $transition = Transitions::isRole(CustomRole::base($role, $this->access->roles((string) $organization->id)) ?? $role);
        $from = $sending?->organization;
        if (! $transition) {
            if ($from !== null) {
                $this->refuse('Eine abgebende Schule gibt es nur für Rollen im Übertritt (UT12).');
            }
            $this->assertMember($organization, $account, 'Das Konto');

            return;
        }
        $member = Membership::query()->where('account_id', $account->id)->where('organization_id', $organization->id)->where('status', Membership::CONFIRMED)->exists();
        $areas = $this->areasAnywhere($account);
        // eine Lehrperson darf auch Elternteil sein: dann belegt eine wirksame Rolle an einer der beiden Schulen, dass sie dort arbeitet
        if (isset($areas['pupil']) || (isset($areas['parent']) && ! ($member && $this->isStaff($account, array_filter([$organization, $from]))))) {
            $this->refuse('Rollen im Übertritt gibt es nur für Konten von Mitarbeitenden, nie für Lernende oder Eltern (UT12).');
        }
        if ($from !== null) {
            if (strtolower((string) $from->id) === strtolower((string) $organization->id)) {
                $this->refuse('Die abgebende und die aufnehmende Schule sind nicht dieselbe (UT12).');
            }
            $this->assertMember($from, $account, 'An der abgebenden Schule: Das Konto');
        } elseif ($sending === null) {
            $this->assertMember($organization, $account, 'Ohne Angabe zur abgebenden Schule (UT12): Das Konto');
        }
    }

    /**
     * Bereiche aller offenen Rollen des Kontos an allen Schulen, wie bei {@see pupilsOrGuardians()}: im Zweifel zählt eine Rolle mit.
     *
     * @return array<string, true>
     */
    private function areasAnywhere(Account $account): array
    {
        $out = [];
        $rows = RoleAssignment::query()->where('account_id', $account->id)
            ->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', Carbon::now()))->distinct()->get(['organization_id', 'function_role']);
        foreach ($rows->groupBy('organization_id') as $organizationId => $assignments) {
            // auch archivierte eigene Rollen
            $own = OrganizationRole::query()->where('organization_id', $organizationId)->pluck('parent', 'role_key')->all();
            foreach ($assignments as $assignment) {
                $out[explode('.', CustomRole::base($assignment->function_role, $own) ?? $assignment->function_role)[0]] = true;
            }
        }

        return $out;
    }

    /**
     * Führt das Konto an einer dieser Schulen jetzt eine wirksame Rolle von Mitarbeitenden, mit bestätigter Zugehörigkeit?
     *
     * @param  array<Organization>  $organizations
     */
    private function isStaff(Account $account, array $organizations): bool
    {
        foreach ($organizations as $organization) {
            $parents = $this->access->roles((string) $organization->id);
            $roles = $this->current(RoleAssignment::query()->where('account_id', $account->id)->where('organization_id', $organization->id)
                ->where('state', RoleAssignment::ACTIVE), Carbon::now())
                ->whereExists(Membership::query()->where('account_id', $account->id)->where('organization_id', $organization->id)->where('status', Membership::CONFIRMED)->toBase())
                ->pluck('function_role');
            foreach ($roles as $role) {
                if ($role === 'org_admin' || AccessRole::eligible($role, $parents)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function assertMember(Organization $organization, Account $account, string $label): void
    {
        $confirmed = Membership::query()->where('account_id', $account->id)->where('organization_id', $organization->id)
            ->where('status', Membership::CONFIRMED)->exists();
        if (! $confirmed) {
            $this->refuse("{$label} hat keine bestätigte Zugehörigkeit zu dieser Organisation (I14).");
        }
    }

    /** @param  list<string>  $states */
    private function assertState(RoleAssignment $assignment, array $states): void
    {
        if (! in_array($assignment->state, $states, true)) {
            $this->refuse("Im Zustand «{$assignment->state}» ist dieser Schritt nicht möglich.");
        }
    }

    /** @param  list<string>  $problems */
    private function fail(array $problems): void
    {
        if ($problems !== []) {
            $this->refuse(implode(' ', array_values(array_unique($problems))));
        }
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_assignment', $message);
    }
}
