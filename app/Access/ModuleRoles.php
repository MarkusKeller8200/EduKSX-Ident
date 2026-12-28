<?php

namespace App\Access;

use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use App\Models\ModuleAssignment;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use App\Portal\PortalOperators;
use Carbon\CarbonInterface;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rollen eines Moduls vergeben, entziehen, aussetzen und wieder aufheben (#183; Architektur KONZEPT-ROLLEN §8m). Das Modul
 * stösst nur an; entschieden und gespeichert wird hier, aus dem eigenen Bestand (VM7). Fehlt eine Angabe, entsteht nichts.
 *
 * - {@see perform()}: Schritte einer Person mit dem Recht zu vergeben, erst nach ihrem Beleg mit Passkey
 *   (Bestätigungsseite). {@see decide()} sagt vorher dasselbe, ohne etwas zu ändern.
 * - {@see approve()} und die übrigen Schritte der Rechteverwaltung der Schule: im Schulportal durch die Person selbst, ohne
 *   Portal über den Befehl `ident:module-role` auf schriftlichen Auftrag. Beide Wege prüfen dasselbe.
 *
 * Alle Schritte eines Moduls an einer Schule laufen nacheinander (Sperre des Sperrstands).
 */
final class ModuleRoles
{
    public const ASSIGN = 'assign';

    public const REVOKE = 'revoke';

    public const SUSPEND = 'suspend';

    public const RESUME = 'resume';

    public const ACTIONS = [self::ASSIGN, self::REVOKE, self::SUSPEND, self::RESUME];

    /** Höchstdauer einer Vergabe in Monaten (VM6), einer Aussetzung allein und mit Bestätigung in Tagen (VM10). */
    public const ASSIGN_MONTHS = 12;

    public const SUSPEND_ALONE_DAYS = 30;

    public const SUSPEND_DAYS = 90;

    /** Wartefrist der zweiten Person (MX22) und Frist der Sichtung (VM13) in Tagen. */
    public const WAITING_DAYS = 7;

    public const SIGHT_DAYS = 30;

    public function __construct(private readonly ModulePeople $people, private readonly AccessChanges $changes, private readonly AssignmentTokenIds $tokens,
        private readonly AccessNotices $notices) {}

    /**
     * Schritt ausführen. Alle Regeln werden unter Sperre neu geprüft.
     *
     * @param  string  $action  einer aus {@see ACTIONS}
     * @param  ?string  $until  letzter Tag (JJJJ-MM-TT, Schweizer Zeit)
     * @param  ?string  $step  Referenz des Vorgangs (Bestätigungsseite), fürs Protokoll beider Seiten (VM14)
     * @return string Ausgang: assigned, requested, revoked, suspended oder resumed
     */
    public function perform(string $action, ConnectedModule $module, Organization $organization, Account $actor, Account $person, string $role, ?string $until = null, ?string $reason = null, ?string $step = null): string
    {
        try {
            return DB::transaction(function () use ($action, $module, $organization, $actor, $person, $role, $until, $reason, $step): string {
                [$scope, $people] = $this->open($module, $organization, [$actor->id, $person->id]);
                $outcome = $this->decide($action, $scope, $people[strtolower($actor->id)], $people[strtolower($person->id)], $role, $until, $reason);
                $target = $people[strtolower($person->id)];
                match ($action) {
                    self::ASSIGN => $this->assign($scope, $target, $actor->id, $role, self::end((string) $until), $outcome === 'requested'),
                    self::REVOKE => $this->revoke($scope, $target, $role, 'revoked'),
                    self::SUSPEND => $this->suspend($scope, $target, $actor->id, $role, self::end((string) $until), (string) $reason, $outcome === 'requested'),
                    default => $this->resume($target, $role, 'resumed'),
                };
                $kind = $outcome === 'requested' && $action === self::SUSPEND ? 'suspend_requested' : $outcome;
                DB::table('module_role_acts')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organization->id, 'module_id' => $module->id,
                    'account_id' => $person->id, 'actor_id' => $actor->id, 'role' => $role, 'kind' => $kind, 'created_at' => Carbon::now()]);
                $this->notices->moduleRolesOpen($organization->id);
                $this->log($scope, $kind, $person->id, $role, new Actor('account', $actor->id), array_filter(['until' => $until, 'suspension_reason' => $reason, 'step' => $step]));

                return $outcome;
            });
        } catch (ModuleRoleRefused $e) {
            $this->refused($e, $action, $module, $organization, $actor->id, $person->id, $role);

            throw $e;
        }
    }

    /** Vorschau für die Bestätigungsseite: derselbe Ausgang wie {@see perform()}, ohne etwas zu ändern. Auch ein abgewiesener Versuch steht im Protokoll. */
    public function preview(string $action, ConnectedModule $module, Organization $organization, Account $actor, Account $person, string $role, ?string $until = null, ?string $reason = null): string
    {
        try {
            $scope = $this->people->scope($module, $organization) ?? throw self::unavailable();
            $people = $this->people->load($scope, [$actor->id, $person->id]);

            return $this->decide($action, $scope, $people[strtolower($actor->id)], $people[strtolower($person->id)], $role, $until, $reason);
        } catch (ModuleRoleRefused $e) {
            $this->refused($e, $action, $module, $organization, $actor->id, $person->id, $role);

            throw $e;
        }
    }

    /**
     * Was der Schritt ergäbe, ohne ihn auszuführen (VM4 bis VM6, VM9 bis VM11, VM13).
     *
     * @throws ModuleRoleRefused
     */
    public function decide(string $action, ModuleScope $scope, ModulePerson $actor, ModulePerson $person, string $role, ?string $until = null, ?string $reason = null, ?GranterFacts $facts = null): string
    {
        if ($actor->granting($scope) === null) {
            self::no('no_right', 'Die handelnde Person darf in diesem Modul keine Rollen vergeben (VM4).');
        }
        if ($actor->accountId === $person->accountId) {
            self::no('self', 'An der eigenen Person ändert niemand etwas (VM4, VM11).');
        }
        if (! $person->member) {
            self::no('not_member', 'Die Person gehört der Schule nicht an (VM4).');
        }
        if (in_array($action, [self::ASSIGN, self::SUSPEND], true)) {
            if ($person->granting($scope) !== null) {
                self::no('person_grants', 'Wer selbst vergeben darf, erhält und verliert Rollen nur über die Rechteverwaltung der Schule (VM4, VM11).');
            }
            $facts ??= $this->facts($scope, $actor->accountId);
            if ($facts->reviewPending) {
                throw new ModuleRoleRefused(ModuleRoleRefused::REVIEW_PENDING, 'review_pending', 'Frühere Schritte sind seit über 30 Tagen nicht gesichtet (VM13).');
            }
        }

        return match ($action) {
            self::ASSIGN => $this->decideAssign($scope, $person, $role, $until),
            self::REVOKE => isset($person->running[$role]) || isset($person->requests[$role]) ? 'revoked' : self::changed('Es gibt keine Modulzuweisung für diese Rolle.'),
            self::SUSPEND => $this->decideSuspend($scope, $facts ?? $this->facts($scope, $actor->accountId), $person, $role, $until, $reason),
            self::RESUME => isset($person->suspensions[$role]) || isset($person->suspensionRequests[$role]) ? 'resumed' : self::changed('Diese Rolle ist nicht ausgesetzt.'),
            default => self::no('unknown_action', 'Diesen Schritt gibt es nicht.'),
        };
    }

    /** Liegen Schritte aus dem Modul länger als {@see SIGHT_DAYS} Tage ungesichtet (VM13)? */
    public function reviewPending(ModuleScope $scope): bool
    {
        return DB::table('module_role_acts')->where('organization_id', $scope->organization->id)->where('module_id', $scope->module->id)
            ->whereNull('sighted_at')->where('created_at', '<', Carbon::now()->subDays(self::SIGHT_DAYS))->exists();
    }

    /** @param  ?RoleSuspension  $except  dieser Antrag zählt nicht als offener Vorgang: Über ihn wird gerade entschieden */
    public function facts(ModuleScope $scope, string $actorId, ?RoleSuspension $except = null): GranterFacts
    {
        $key = ['organization_id' => $scope->organization->id, 'module_id' => $scope->module->id];

        return new GranterFacts($this->reviewPending($scope),
            DB::table('module_role_acts')->where($key)->where('actor_id', $actorId)->whereNull('sighted_at')
                ->when($except !== null, fn ($q) => $q->whereNot(fn ($own) => $own->where(['kind' => 'suspend_requested', 'account_id' => $except?->account_id, 'role' => $except?->role])))->exists()
                || ModuleAssignment::query()->where($key)->where('granted_by', $actorId)->where('state', ModuleAssignment::REQUESTED)->exists()
                || RoleSuspension::query()->where($key)->where('suspended_by', $actorId)->where('state', RoleSuspension::REQUESTED)->when($except !== null, fn ($q) => $q->whereKeyNot($except?->id))->exists()
                || array_any(app(AssignmentReview::class)->due($scope->organization->id), fn (RoleAssignment $a): bool => strtolower($a->account_id) === strtolower($actorId)),   // ihre eigene Funktion wird gerade überprüft (VS9)
            DB::table('module_role_acts')->where($key)->where('actor_id', $actorId)->whereIn('kind', ['suspended', 'suspend_requested'])
                ->where('created_at', '>=', Carbon::now(AssignmentReview::ZONE)->startOfDay()->utc())->count());
    }

    /**
     * Fristen als Tage für die Seite der Vergabe.
     *
     * @return array{earliest_end: string, assign_until: string, suspend_alone_until: string, suspend_until: string}
     */
    public static function limits(): array
    {
        $today = Carbon::now(AssignmentReview::ZONE)->startOfDay();

        return ['earliest_end' => $today->toDateString(), 'assign_until' => $today->copy()->addMonthsNoOverflow(self::ASSIGN_MONTHS)->subDay()->toDateString(),
            'suspend_alone_until' => $today->copy()->addDays(self::SUSPEND_ALONE_DAYS - 1)->toDateString(), 'suspend_until' => $today->copy()->addDays(self::SUSPEND_DAYS - 1)->toDateString()];
    }

    /**
     * Antrag als zweite Person bestätigen (VM5, VM10) oder eine ruhende Zuweisung wieder freigeben (VM3). Die Bestätigende
     * gehört zur Rechteverwaltung der Schule, hat das Recht zu vergeben nicht selbst und ist unabhängig.
     *
     * @param  ?string  $seen  Rechte, die die bestätigende Person vor sich hatte ({@see ModuleScope::seen()}); null = ohne Anzeige (Befehl)
     */
    public function approve(ModuleAssignment|RoleSuspension $request, Account $by, string $order, string $operator, ?string $seen = null): void
    {
        $this->managed($request, $by, $order, $operator, function (ModuleScope $scope, ModulePerson $approver, ModulePerson $person, ModuleAssignment|RoleSuspension $row) use ($by, $seen): string {
            if (! in_array($row->state, [ModuleAssignment::REQUESTED, ModuleAssignment::RESTING], true)) {
                self::changed('Hier ist nichts mehr zu bestätigen: Jemand hat schon entschieden.');
            }
            if ($row instanceof ModuleAssignment && ! AssignableRoles::enabled()) {
                self::no('switched_off', 'Die Vergabe im Modul ist ausgeschaltet. Bestätigen lässt sich erst wieder, wenn sie eingeschaltet ist.');
            }
            if ($row instanceof ModuleAssignment && $seen !== null && $seen !== $scope->seen($row->role)) {
                self::changed('Die Rechte dieser Rolle haben sich geändert. Bitte die Seite neu laden und nochmals prüfen.');
            }
            if (! $approver->decides($scope, self::WAITING_DAYS)) {
                self::no('no_authority', 'Bestätigen kann nur eine genehmigende Stelle der Schule (org_admin, governance.data_owner, board.president), die es seit mindestens 7 Tagen ist (VM5, MX22).');
            }
            if ($approver->granting($scope) !== null) {
                self::no('not_independent', 'Wer in diesem Modul selbst vergeben darf, bestätigt nichts: Die Verwaltung des Moduls ist nicht unter sich (VM5).');
            }
            if ($row instanceof ModuleAssignment && $row->state === ModuleAssignment::RESTING) {
                if ($row->granted_by !== null && ($row->granted_by === $by->id || isset($approver->traces[ModulePeople::grantedBy($scope->organization->id, $row->granted_by)]))) {
                    self::no('not_independent', 'Die bestätigende Person ist nicht unabhängig (VM5).');
                }
                $this->assertHolds($scope, $person, $row->role);
                $row->forceFill(['state' => ModuleAssignment::ACTIVE, 'second_person' => true, 'approved_by' => $by->id, 'decided_at' => Carbon::now()])->save();

                return 'resting_confirmed';
            }
            $requester = $row instanceof ModuleAssignment ? $row->granted_by : $row->suspended_by;
            if ($requester === null) {
                self::no('requester_gone', 'Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden.');
            }
            if ($requester === $by->id || isset($approver->traces[ModulePeople::grantedBy($scope->organization->id, $requester)])) {
                self::no('not_independent', 'Bestätigen muss eine andere Person, die von der antragstellenden in den letzten 12 Monaten keine Modulzuweisung erhalten hat (VM5).');
            }
            $asker = $this->people->load($scope, [$requester])[strtolower($requester)];
            if ($asker->granting($scope) === null || $person->granting($scope) !== null) {
                self::no('no_right', 'Die antragstellende Person darf nicht mehr vergeben, oder die betroffene Person darf es inzwischen selbst (VM4).');
            }
            if ($row instanceof ModuleAssignment) {
                $this->assertHolds($scope, $person, $row->role);
                $this->activate($scope, $person, $row, $by->id);

                return 'assigned';
            }
            self::assertSuspending();
            // dieselben Grenzen wie beim Anstossen: Seither kann sich alles geändert haben (VM7, VM11)
            $this->assertSuspendable($scope, $person, $row->role, $this->facts($scope, $requester, $row));
            if (isset($person->suspensions[$row->role])) {
                self::changed('Diese Rolle ist schon ausgesetzt.');
            }
            $row->forceFill(['state' => RoleSuspension::ACTIVE, 'since' => Carbon::now(), 'approved_by' => $by->id])->save();
            $this->takeEffect($scope, $person, $row->role);

            return 'suspended';
        });
    }

    /** Antrag ablehnen (Rechteverwaltung der Schule). */
    public function reject(ModuleAssignment|RoleSuspension $request, Account $by, string $order, string $operator): void
    {
        $this->managed($request, $by, $order, $operator, function (ModuleScope $scope, ModulePerson $approver, ModulePerson $person, ModuleAssignment|RoleSuspension $row): string {
            $this->assertManages($scope, $approver);
            if ($row->state !== ModuleAssignment::REQUESTED) {
                self::changed('Der Antrag ist nicht mehr offen.');
            }
            $row->forceFill(['state' => ModuleAssignment::REJECTED, 'ended_at' => Carbon::now(), 'end_reason' => 'rejected'])->save();

            return $row instanceof ModuleAssignment ? 'request_rejected' : 'suspend_rejected';
        });
    }

    /** Modulzuweisung entziehen oder Aussetzung aufheben (VM9, VM11), durch die Rechteverwaltung der Schule. */
    public function withdraw(ModuleAssignment|RoleSuspension $row, Account $by, string $order, string $operator): void
    {
        $this->managed($row, $by, $order, $operator, function (ModuleScope $scope, ModulePerson $approver, ModulePerson $person, ModuleAssignment|RoleSuspension $row): string {
            $this->assertManages($scope, $approver);
            if ($row instanceof RoleSuspension) {
                $this->resume($person, $row->role, 'management');

                return 'resumed';
            }
            $this->revoke($scope, $person, $row->role, 'management');

            return 'revoked';
        });
    }

    /** Lässt sich eine bisher lokal geführte Rolle als Modulzuweisung übernehmen (#159, UE5)? Nie, wenn sie eine zweite Person braucht. */
    public function mayTakeOver(ModuleScope $scope, string $byId, ModulePerson $person, string $role): bool
    {
        return AssignableRoles::enabled() && strtolower($byId) !== $person->accountId && $person->granting($scope) === null && in_array($role, $scope->assignable(), true)
            && $person->member && ! $person->excluded && ! $scope->needsSecond($role)
            && ! isset($person->running[$role]) && ! isset($person->requests[$role]) && ! isset($person->suspensions[$role]) && ! isset($person->suspensionRequests[$role]);
    }

    /** Bisher lokal geführte Rolle übernehmen (#159, KONZEPT-ROLLEN §8n UE5), durch die Rechteverwaltung der Schule nach einem Vorschlag. */
    public function takeOver(ConnectedModule $module, Organization $organization, Account $by, Account $person, string $role, ?string $until, string $order): void
    {
        DB::transaction(function () use ($module, $organization, $by, $person, $role, $until, $order): void {
            [$scope, $people] = $this->open($module, $organization, [$by->id, $person->id]);
            $target = $people[strtolower($person->id)];
            if (! $this->mayTakeOver($scope, $by->id, $target, $role)) {
                self::no('not_possible', 'Diese Rolle lässt sich nicht im Modul allein vergeben.');
            }
            $this->assertDay($until, self::limits()['assign_until']);
            $this->assign($scope, $target, $by->id, $role, self::end((string) $until), false);
            $this->log($scope, 'assigned', $person->id, $role, new Actor('account', $by->id), ['until' => $until, 'order' => $order, 'management' => true]);
        });
    }

    /**
     * Schritte aus dem Modul sichten (VM13): durch eine Person, die weder gehandelt hat noch betroffen ist noch vergeben
     * darf. Eigene bleiben offen. Gibt die Anzahl zurück.
     *
     * @param  ?list<string>  $only  nur diese Schritte: Was seit dem Öffnen der Seite dazukam, hat niemand gesehen
     */
    public function sight(ConnectedModule $module, Organization $organization, Account $by, string $order, string $operator, ?array $only = null): int
    {
        return DB::transaction(function () use ($module, $organization, $by, $order, $operator, $only): int {
            [$scope, $people] = $this->open($module, $organization, [$by->id]);
            if (! $people[strtolower($by->id)]->sights($scope)) {
                self::no('no_authority', 'Sichten kann eine genehmigende Stelle, Informationssicherheit oder Datenschutz der Schule, die in diesem Modul nicht selbst vergeben darf (VM13).');
            }
            $count = DB::table('module_role_acts')->where('organization_id', $organization->id)->where('module_id', $module->id)->whereNull('sighted_at')
                ->when($only !== null, fn ($q) => $q->whereIn('id', $only))
                ->where(fn ($q) => $q->whereNull('account_id')->orWhere('account_id', '!=', $by->id))->where(fn ($q) => $q->whereNull('actor_id')->orWhere('actor_id', '!=', $by->id))
                ->update(['sighted_at' => Carbon::now(), 'sighted_by' => $by->id]);
            SecurityLog::step('ident.module_role.sighted', null, 'ok', $organization->id,
                ['module' => $module->module_key, 'count' => $count, 'order' => $order], self::behalf($operator), new Actor('account', $by->id));

            return $count;
        });
    }

    /** Laufende Modulzuweisung beenden, innerhalb der Transaktion des Aufrufers. */
    public function finish(ModuleAssignment $assignment, string $reason, string $module): void
    {
        $running = in_array($assignment->state, ModuleAssignment::RUNNING, true);
        $effective = $assignment->state === ModuleAssignment::ACTIVE && $assignment->valid_until > Carbon::now();
        $assignment->forceFill(['state' => $running ? ModuleAssignment::ENDED : ModuleAssignment::REJECTED, 'ended_at' => Carbon::now(), 'end_reason' => $reason])->save();
        if ($effective) {
            $this->changes->record($assignment->organization_id, 'assignment', 'revoked', strtolower($assignment->token_id), [$module]);
        }
    }

    /** Die Kennung im Token entwerten und eine neue vergeben: Kein Token im Umlauf gibt die Rolle noch. */
    public function renewToken(ModuleAssignment $assignment, string $module): void
    {
        $this->changes->record($assignment->organization_id, 'assignment', 'revoked', strtolower($assignment->token_id), [$module]);
        $assignment->forceFill(['token_id' => (string) Str::uuid7()])->save();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function log(ModuleScope $scope, string $kind, string $personId, string $role, Actor $actor, array $details = [], ?string $reason = null): void
    {
        SecurityLog::step("ident.module_role.{$kind}", ['type' => 'account', 'id' => $personId], 'ok', $scope->organization->id,
            ['module' => $scope->module->module_key, 'role' => $role, ...$details], $reason, $actor);
    }

    private function decideAssign(ModuleScope $scope, ModulePerson $person, string $role, ?string $until): string
    {
        $this->assertHolds($scope, $person, $role);
        $this->assertDay($until, self::limits()['assign_until']);
        if (isset($person->requests[$role]) || isset($person->suspensions[$role]) || isset($person->suspensionRequests[$role])) {
            self::no('in_progress', 'Für diese Rolle ist schon ein Antrag offen, oder sie ist ausgesetzt.');
        }

        return $scope->needsSecond($role) ? 'requested' : 'assigned';
    }

    private function decideSuspend(ModuleScope $scope, GranterFacts $facts, ModulePerson $person, string $role, ?string $until, ?string $reason): string
    {
        self::assertSuspending();
        $this->assertSuspendable($scope, $person, $role, $facts);
        if (isset($person->suspensions[$role]) || isset($person->suspensionRequests[$role])) {
            self::changed('Diese Rolle ist schon ausgesetzt, oder es ist ein Antrag offen.');
        }
        $this->assertDay($until, self::limits()['suspend_until']);
        if (! isset(RoleSuspension::REASONS[(string) $reason])) {
            self::no('reason', 'Der Grund steht nicht in der Liste (VM10).');
        }
        if ($facts->suspendedToday >= max(1, (int) config('ident.module_roles.suspensions_per_day', 5))) {
            throw new ModuleRoleRefused(ModuleRoleRefused::LIMIT_REACHED, 'limit_reached', 'Die Höchstzahl der Aussetzungen für heute ist erreicht (VM10).');
        }
        $alone = (string) $until <= self::limits()['suspend_alone_until'] && ! isset($person->traces[ModulePeople::suspended($scope->organization->id, $scope->module->id, $role)]);

        return $alone ? 'suspended' : 'requested';
    }

    /** Grenzen des Aussetzens, die beim Anstossen und beim Bestätigen gleich gelten (VM11). */
    private function assertSuspendable(ModuleScope $scope, ModulePerson $person, string $role, GranterFacts $facts): void
    {
        if (! $scope->suspendable($role)) {
            self::no('not_suspendable', 'Diese Rolle lässt sich nicht aussetzen (VM11).');
        }
        if (! isset($person->fromFunctions[$role]) && ($person->running[$role]->state ?? null) !== ModuleAssignment::ACTIVE) {
            self::changed('Die Person hat diese Rolle nicht.');
        }
        $own = CustomRole::of($scope->access);
        if (array_any($person->fromFunctions[$role] ?? [], fn (RoleAssignment $a): bool => AccessRole::isGovernance($a->function_role, $own))) {
            // auch, wenn erst die Schule die Rolle dieser Funktion zugeordnet hat: Die Verwaltung eines Moduls schränkt die Aufsicht nie ein
            self::no('governance', 'Diese Rolle stammt aus einer Funktion der Governance und lässt sich nicht im Modul aussetzen (VM11).');
        }
        if (($person->decides($scope) || $person->sights($scope)) && $facts->openMatters) {
            self::no('involved', 'Diese Person kann über einen offenen Schritt der handelnden Person entscheiden oder ihn sichten (VM11 d).');
        }
    }

    /** Darf die Person diese Rolle als Modulzuweisung haben (VM3, VM4)? */
    private function assertHolds(ModuleScope $scope, ModulePerson $person, string $role): void
    {
        if (! in_array($role, $scope->assignable(), true)) {
            self::no('not_released', 'Diese Rolle ist nicht für die Vergabe im Modul freigegeben (VM3).');
        }
        if (! $person->member || $person->excluded) {
            self::no('not_eligible', 'Diese Person erhält im Modul keine Rolle (VM4).');
        }
    }

    private function assertManages(ModuleScope $scope, ModulePerson $by): void
    {
        if (! $by->decides($scope)) {
            self::no('no_authority', 'Das kann nur eine genehmigende Stelle der Schule (org_admin, governance.data_owner, board.president).');
        }
    }

    private function assertDay(?string $until, string $latest): void
    {
        $day = $until === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) !== 1 ? null : Carbon::createFromFormat('!Y-m-d', $until);
        if ($day === null || $day->toDateString() !== $until || $until < self::limits()['earliest_end'] || $until > $latest) {
            self::no('until', "Das Ende fehlt oder liegt ausserhalb der Frist (spätestens {$latest}).");
        }
    }

    private function assign(ModuleScope $scope, ModulePerson $person, string $actorId, string $role, Carbon $until, bool $request): void
    {
        $row = new ModuleAssignment(['organization_id' => $scope->organization->id, 'module_id' => $scope->module->id, 'account_id' => $person->accountId,
            'role' => $role, 'state' => ModuleAssignment::REQUESTED, 'token_id' => (string) Str::uuid7(), 'valid_until' => $until, 'granted_by' => $actorId]);
        if ($request) {
            $row->save();
        } else {
            $this->activate($scope, $person, $row, null);
        }
    }

    /** Wirksam machen. Eine laufende Zuweisung derselben Rolle geht ohne Unterbruch über und behält ihren Beginn (VM6). */
    private function activate(ModuleScope $scope, ModulePerson $person, ModuleAssignment $row, ?string $approvedBy): void
    {
        $now = Carbon::now();
        $grantedBy = $row->granted_by;
        $running = $person->running[$row->role] ?? null;
        $fields = ['state' => ModuleAssignment::ACTIVE, 'valid_until' => $row->valid_until, 'granted_by' => $grantedBy, 'approved_by' => $approvedBy,
            'second_person' => $approvedBy !== null, 'decided_at' => $now];
        if ($running !== null) {
            if ($row->exists) {
                $row->delete();   // der Antrag geht in der laufenden Zuweisung auf
            }
            $running->forceFill($fields)->save();
        } else {
            $row->forceFill([...$fields, 'valid_from' => $now])->save();
        }
        if ($grantedBy !== null) {
            $this->trace($person->accountId, 'granted', $scope->organization->id, ModulePeople::grantedBy($scope->organization->id, $grantedBy));
        }
    }

    private function revoke(ModuleScope $scope, ModulePerson $person, string $role, string $reason): void
    {
        foreach (array_filter([$person->running[$role] ?? null, $person->requests[$role] ?? null]) as $assignment) {
            $this->finish($assignment, $reason, $scope->module->module_key);
        }
    }

    private function suspend(ModuleScope $scope, ModulePerson $person, string $actorId, string $role, Carbon $until, string $reason, bool $request): void
    {
        RoleSuspension::query()->create(['organization_id' => $scope->organization->id, 'module_id' => $scope->module->id, 'account_id' => $person->accountId, 'role' => $role,
            'reason' => $reason, 'state' => $request ? RoleSuspension::REQUESTED : RoleSuspension::ACTIVE, 'since' => $request ? null : Carbon::now(), 'until' => $until, 'suspended_by' => $actorId]);
        if (! $request) {
            $this->takeEffect($scope, $person, $role);
        }
    }

    /** Aussetzung sofort wirksam machen: Kein Token im Umlauf gibt die Rolle noch, gleich woher sie stammt (VM10). */
    private function takeEffect(ModuleScope $scope, ModulePerson $person, string $role): void
    {
        foreach ($person->fromFunctions[$role] ?? [] as $assignment) {
            $this->tokens->rotate($assignment, $scope->module->module_key);
        }
        if (($person->running[$role]->state ?? null) === ModuleAssignment::ACTIVE) {
            $this->renewToken($person->running[$role], $scope->module->module_key);
        }
        $this->trace($person->accountId, 'suspended', $scope->organization->id, ModulePeople::suspended($scope->organization->id, $scope->module->id, $role));
    }

    private function resume(ModulePerson $person, string $role, string $reason): void
    {
        foreach (array_filter([$person->suspensions[$role] ?? null, $person->suspensionRequests[$role] ?? null]) as $suspension) {
            $suspension->forceFill(['state' => $suspension->state === RoleSuspension::ACTIVE ? RoleSuspension::ENDED : RoleSuspension::REJECTED,
                'ended_at' => Carbon::now(), 'end_reason' => $reason])->save();
        }
    }

    private function trace(string $accountId, string $kind, string $organizationId, string $fingerprint): void
    {
        DB::table('module_role_traces')->updateOrInsert(['account_id' => $accountId, 'fingerprint' => $fingerprint], ['kind' => $kind, 'school' => ModulePeople::school($organizationId), 'noted_on' => Carbon::now()->toDateString()]);
    }

    /**
     * Schritt der Rechteverwaltung an einer bestehenden Zeile: nie an der eigenen Person, frisch gelesen und unter Sperre.
     *
     * @param  callable(ModuleScope, ModulePerson, ModulePerson, ModuleAssignment|RoleSuspension): string  $step
     */
    private function managed(ModuleAssignment|RoleSuspension $row, Account $by, string $order, string $operator, callable $step): void
    {
        try {
            DB::transaction(function () use ($row, $by, $order, $operator, $step): void {
                [$scope, $people] = $this->open($row->module, $row->organization, [$by->id, $row->account_id]);
                $person = $people[strtolower($row->account_id)];
                $open = $row instanceof ModuleAssignment ? [$person->running[$row->role] ?? null, $person->requests[$row->role] ?? null]
                    : [$person->suspensions[$row->role] ?? null, $person->suspensionRequests[$row->role] ?? null];
                $current = array_find($open, fn (ModuleAssignment|RoleSuspension|null $r): bool => $r?->id === $row->id) ?? self::changed('Diese Zuweisung, Aussetzung oder dieser Antrag ist nicht mehr offen.');
                if ($by->id === $row->account_id) {
                    self::no('self', 'An der eigenen Person ändert niemand etwas (VM4, VM11).');
                }
                $kind = $step($scope, $people[strtolower($by->id)], $person, $current);
                $this->log($scope, $kind, $row->account_id, $row->role, new Actor('account', $by->id), ['order' => $order, 'management' => true], self::behalf($operator));
            });
        } catch (ModuleRoleRefused $e) {
            $this->refused($e, 'management', $row->module, $row->organization, $by->id, $row->account_id, $row->role);

            throw $e;
        }
    }

    /**
     * Stand sperren und lesen: zuerst das Manifest (wie jede Vergabe), dann die Konten, dann der Sperrstand des Moduls an der
     * Schule. Sperre und Löschung eines Kontos nehmen Konto und Sperrstand in derselben Reihenfolge ({@see AccountAccess::lock()}).
     *
     * @param  list<string>  $accountIds
     * @return array{0: ModuleScope, 1: array<string, ModulePerson>}
     */
    private function open(ConnectedModule $module, Organization $organization, array $accountIds): array
    {
        ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->sharedLock()->get(['id']);
        Account::query()->whereKey(array_values(array_unique($accountIds)))->orderBy('id')->sharedLock()->get(['id']);
        $this->changes->hold(strtolower($organization->id), $module->module_key);
        $scope = $this->people->scope($module->refresh(), $organization)
            ?? throw self::unavailable();
        // Abgelaufenes zuerst beenden, nicht erst im nächsten Lauf: Sonst belegte es den Platz einer neuen Zeile
        $due = ['organization_id' => $organization->id, 'module_id' => $module->id];
        foreach (ModuleAssignment::query()->where($due)->whereIn('account_id', $accountIds)->whereIn('state', [ModuleAssignment::REQUESTED, ...ModuleAssignment::RUNNING])->where('valid_until', '<=', Carbon::now())->orderBy('id')->get() as $row) {
            $this->finish($row, 'expired', $module->module_key);
            $this->log($scope, 'ended', $row->account_id, $row->role, Actor::system(), ['cause' => 'expired']);
        }
        foreach (RoleSuspension::query()->where($due)->whereIn('account_id', $accountIds)->whereIn('state', [RoleSuspension::REQUESTED, RoleSuspension::ACTIVE])->where('until', '<=', Carbon::now())->orderBy('id')->get() as $row) {
            $row->forceFill(['state' => $row->state === RoleSuspension::ACTIVE ? RoleSuspension::ENDED : RoleSuspension::REJECTED, 'ended_at' => Carbon::now(), 'end_reason' => 'expired'])->save();
            $this->log($scope, 'suspension_ended', $row->account_id, $row->role, Actor::system(), ['cause' => 'expired']);
        }

        return [$scope, $this->people->load($scope, $accountIds)];
    }

    private function refused(ModuleRoleRefused $e, string $action, ConnectedModule $module, Organization $organization, string $actorId, string $personId, string $role): void
    {
        SecurityLog::step('ident.module_role_refused', ['type' => 'account', 'id' => $personId], 'denied', $organization->id,
            ['module' => $module->module_key, 'role' => $role, 'step' => $action, 'cause' => $e->cause], null, new Actor('account', $actorId));
        if ($e->outcome === ModuleRoleRefused::LIMIT_REACHED) {
            $this->notices->moduleRoleLimit($organization->id);
        }
    }

    /** Ende eines Tages (Schweizer Zeit) als Zeitpunkt in UTC, exklusiv. */
    private static function end(string $day): Carbon
    {
        return Carbon::parse($day, AssignmentReview::ZONE)->startOfDay()->addDay()->utc();
    }

    /** Letzter Tag, an dem etwas noch gilt. */
    public static function day(CarbonInterface $until): string
    {
        return $until->toImmutable()->subSecond()->setTimezone(AssignmentReview::ZONE)->format('Y-m-d');
    }

    /** Aussetzen ist eigens einzuschalten (VM22 l): Das Restrisiko über Userinfo ist zuerst zu bestätigen (BETRIEB §9d). */
    private static function assertSuspending(): void
    {
        if (! AssignableRoles::suspending()) {
            self::no('suspending_off', 'Das Aussetzen ist in dieser Installation nicht eingeschaltet (IDENT_MODULE_ROLES_SUSPENDING).');
        }
    }

    /** Fürs Protokoll: Schritte im Schulportal macht die Schule selbst, alle anderen der Betrieb auf Auftrag. */
    private static function behalf(string $operator): ?string
    {
        return $operator === PortalOperators::SCHOOL ? null : "Betreiber {$operator}";
    }

    private static function unavailable(): ModuleRoleRefused
    {
        return new ModuleRoleRefused(ModuleRoleRefused::UNAVAILABLE, 'module_unavailable', 'Das Modul ist an dieser Schule nicht verfügbar.');
    }

    private static function no(string $cause, string $message): never
    {
        throw new ModuleRoleRefused(ModuleRoleRefused::NOT_POSSIBLE, $cause, $message);
    }

    private static function changed(string $message): never
    {
        throw new ModuleRoleRefused(ModuleRoleRefused::CHANGED, 'changed', $message);
    }
}
