<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Claims\AssignmentStart;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use DateTimeImmutable;
use EduKSX\Core\Access\PlatformAssignments as CoreRules;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Plattformrollen je Modul (#36 T8; Rollenkonzept R45, E41, E61, E62, E64, E87, E88; Architektur RO13). Fristen aus
 * eduksx/core, damit Ident und der lokale Betrieb gleich entscheiden (R44).
 *
 * - **Stufe standard (E41):** Antrag und Bestätigung durch eine zweite Person des Plattformbetriebs: anderes Konto und
 *   anderes Betreiberkürzel als der Antrag, nie das begünstigte Konto. Höchstens 12 Monate, Überprüfung alle 6 Monate.
 * - **Stufe light (E88):** nur für Rollen, die das freigegebene Manifest als fachlich kennzeichnet. Es vergibt ein Konto
 *   mit Plattformrecht der Rechteverwaltung und ohne Kontrollrecht; wirksam sofort. Der Plattformbetrieb sichtet nach
 *   (andere Person), Überprüfung jährlich, nie durch die Person, die vergeben hat.
 * - Nach versäumter Überprüfung sperrt der tägliche Lauf nach 30 Tagen; die letzte wirksame Rechteverwaltung eines
 *   Moduls wird nicht gesperrt, sondern gemeldet, und lässt sich nicht entziehen.
 * - Nur Personenkonten (E64). Die Rolle «Informationssicherheit der Plattform» des Core ist gesperrt, bis Aufgabe und
 *   Grundlage geklärt sind (RO16, PP12).
 * - Funktionstrennung (PP5, PP10; #253): Betriebsrolle und Informationssicherheit der Plattform nie zusammen und nie innert
 *   12 Monaten nacheinander, in keinem Modul. Grenze wie im Core: geprüft je Konto, zwei Konten derselben Person erkennt Ident nicht.
 *
 * Sperrreihenfolge: Manifeste, beteiligte Konten, dann die Sicherheitsversion der Plattform des Moduls.
 */
final class PlatformAssignments
{
    /** Anträge ohne Entscheid verfallen. */
    public const REQUEST_DAYS = 30;

    /** So viele Tage vor dem Ende lässt sich die Nachfolge beantragen. */
    public const RENEW_DAYS = 60;

    public function __construct(private readonly AccessRegister $register, private readonly AccessChanges $changes) {}

    /** Plattformrolle beantragen (E41); wirksam erst mit {@see approve()}. */
    public function request(ConnectedModule $module, Account $account, string $role, DateTimeImmutable $until, Account $by, string $order, string $operator): PlatformAssignment
    {
        return $this->within($module, [$account->id, $by->id], fn (array $access): PlatformAssignment => $this->create($module, $account, $role, $until, $by, $order, $operator, $access, PlatformAssignment::STANDARD));
    }

    /** Fachliche Plattformrolle in der leichten Stufe vergeben (E88); sofort wirksam, danach zu sichten. */
    public function grant(ConnectedModule $module, Account $account, string $role, DateTimeImmutable $until, Account $by, string $order, string $operator): PlatformAssignment
    {
        return $this->within($module, [$account->id, $by->id], function (array $access) use ($module, $account, $role, $until, $by, $order, $operator): PlatformAssignment {
            if (! in_array($role, PlatformManifest::lightRoles($access), true)) {
                $this->refuse('Die Rolle ist keine fachliche Plattformrolle dieses Moduls; sie braucht einen Antrag und eine zweite Person (E41, E87).');
            }
            if (! $this->isGranter($module, $access, $by)) {
                $this->refuse('Das vergebende Konto hat in diesem Modul keine wirksame Rechteverwaltung der Plattform, oder sie trifft mit einem Kontrollrecht zusammen (E88).');
            }

            return $this->create($module, $account, $role, $until, $by, $order, $operator, $access, PlatformAssignment::LIGHT);
        });
    }

    /** Antrag bestätigen: zweite Person mit eigenem Konto und eigenem Betreiberkürzel (E41). */
    public function approve(PlatformAssignment $assignment, Account $by, string $order, string $operator): PlatformAssignment
    {
        return $this->change($assignment, [RoleAssignment::REQUESTED], $by, function (PlatformAssignment $a, array $access) use ($by, $order, $operator): void {
            if ($a->requested_by === null) {
                $this->refuse('Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden (F57).');
            }
            if ($by->id === $a->requested_by || $by->id === $a->account_id) {
                $this->refuse('Bestätigen muss eine zweite Person: nicht die antragstellende und nicht die begünstigte (E41).');
            }
            if (OperatorLog::same($operator, $a->requested_operator)) {
                $this->refuse('Den Antrag bestätigt eine andere Betreiberperson als die, die ihn erfasst hat (E41).');
            }
            if ($a->valid_until <= Carbon::now()) {
                $this->refuse('Die beantragte Gültigkeit ist abgelaufen. Bitte den Antrag neu stellen.');
            }
            $this->assertSeparation($access, $a->account_id, $a->role);
            $this->assertRole($access, $a->role);
            $this->assertUnlocked($a->account_id);
            $now = Carbon::now();
            $a->forceFill(['state' => RoleAssignment::ACTIVE, 'approved_by' => $by->id, 'decided_at' => $now, 'reviewed_at' => $now,
                'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    public function reject(PlatformAssignment $assignment, string $order, string $operator): PlatformAssignment
    {
        return $this->change($assignment, [RoleAssignment::REQUESTED], null, function (PlatformAssignment $a) use ($order, $operator): void {
            $now = Carbon::now();
            $a->forceFill(['state' => RoleAssignment::REJECTED, 'decided_at' => $now, 'ended_at' => $now, 'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    /** Vergabe der leichten Stufe nachträglich sichten (FP6); wer beanstandet, entzieht mit {@see revoke()}. */
    public function sight(PlatformAssignment $assignment, Account $by, string $order, string $operator): PlatformAssignment
    {
        return $this->change($assignment, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED], $by, function (PlatformAssignment $a) use ($by, $order, $operator): void {
            if ($a->tier !== PlatformAssignment::LIGHT || $a->sighted_at !== null) {
                $this->refuse('Sichten lässt sich nur eine noch nicht gesichtete Vergabe der leichten Stufe (FP6).');
            }
            $this->assertIndependent($a, $by, $operator);
            $a->forceFill(['sighted_by' => $by->id, 'sighted_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    /** Überprüfung bestätigen (E41 alle 6 Monate, E88 jährlich): nie die eigene, in der leichten Stufe nie die selbst vergebene. */
    public function review(PlatformAssignment $assignment, Account $by, string $order, string $operator): PlatformAssignment
    {
        return $this->change($assignment, [RoleAssignment::ACTIVE], $by, function (PlatformAssignment $a) use ($by, $order, $operator): void {
            $this->assertReviewer($a, $by, $operator);
            $a->forceFill(['reviewed_by' => $by->id, 'reviewed_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    /** Sofort sperren (R37, E62). */
    public function suspend(PlatformAssignment $assignment, string $order, string $operator): PlatformAssignment
    {
        return $this->change($assignment, [RoleAssignment::ACTIVE], null, function (PlatformAssignment $a) use ($order, $operator): void {
            $a->forceFill(['state' => RoleAssignment::SUSPENDED, 'order_reference' => $order, 'operator' => $operator])->save();
            $this->record($a, 'locked');
        });
    }

    /** Kontrolliert entsperren; gilt zugleich als Überprüfung. */
    public function resume(PlatformAssignment $assignment, Account $by, string $order, string $operator): PlatformAssignment
    {
        return $this->change($assignment, [RoleAssignment::SUSPENDED], $by, function (PlatformAssignment $a, array $access) use ($by, $order, $operator): void {
            $this->assertReviewer($a, $by, $operator);
            $this->assertSeparation($access, $a->account_id, $a->role);
            $this->assertRole($access, $a->role);
            $a->forceFill(['state' => RoleAssignment::ACTIVE, 'resumed_at' => Carbon::now(), 'reviewed_by' => $by->id, 'reviewed_at' => Carbon::now(),
                'order_reference' => $order, 'operator' => $operator])->save();
            $this->record($a, 'unlocked');
        });
    }

    /** Entziehen; die letzte wirksame Rechteverwaltung der Plattform eines Moduls bleibt (E41, wie E37), sie lässt sich sperren. */
    public function revoke(PlatformAssignment $assignment, string $order, string $operator): PlatformAssignment
    {
        return $this->change($assignment, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED], null, function (PlatformAssignment $a, array $access) use ($order, $operator): void {
            if ($a->state === RoleAssignment::ACTIVE && $this->lastAdministration($a, $access)) {
                $this->refuse('Die letzte wirksame Rechteverwaltung der Plattform dieses Moduls lässt sich nicht entziehen, nur sperren (E41).');
            }
            $a->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator])->save();
            $this->record($a, 'revoked');
        });
    }

    /**
     * Einträge des Claims `eduksx_platform` für ein Modul (E61): wirksame Zuweisungen, deren Rolle das freigegebene
     * Manifest noch als Plattformrolle führt.
     *
     * @param  array<string, mixed>  $access
     * @return list<array{role: string, assignment: string, valid_until: string, valid_from?: string}>
     */
    public function entries(Account $account, ConnectedModule $module, array $access, ?DateTimeImmutable $startAt = null): array
    {
        $roles = PlatformManifest::roles($access);
        $out = [];
        foreach ($this->effective($module)->where('account_id', $account->id)->orderBy('id')->get() as $a) {
            if (in_array($a->role, $roles, true)) {
                $out[] = ['role' => $a->role, 'assignment' => strtolower($a->id), 'valid_until' => $a->valid_until->utc()->format('Y-m-d\TH:i:s\Z'),
                    ...($startAt === null ? [] : [AssignmentStart::KEY => AssignmentStart::day($a, $startAt)])];
            }
        }

        return $out;
    }

    /**
     * Konten mit einer gültigen Plattformrolle für das Modul (Bestandsabgleich, BA17); gesperrte zählen mit, wie bei
     * {@see RoleAssignments::assigned()}.
     *
     * @param  array<string, mixed>  $access
     * @param  list<string>  $accountIds
     * @return array<string, true>
     */
    public function assigned(ConnectedModule $module, array $access, array $accountIds): array
    {
        return array_fill_keys($this->valid($module)->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->whereIn('role', PlatformManifest::roles($access))->whereIn('account_id', $accountIds)->distinct()->pluck('account_id')->all(), true);
    }

    /** Beginn der ältesten wirksamen Plattformrolle des Kontos über alle Module; null ohne (#118). */
    public function effectiveSince(Account $account): ?Carbon
    {
        return PlatformAssignment::query()->where('account_id', $account->id)->where('state', RoleAssignment::ACTIVE)
            ->where('valid_until', '>', Carbon::now())->orderBy('decided_at')->first()?->decided_at;
    }

    /** Nächste Überprüfung fällig am; null, solange die Rolle nicht wirksam ist. */
    public static function reviewDue(PlatformAssignment $a): ?Carbon
    {
        return $a->state === RoleAssignment::ACTIVE && $a->reviewed_at !== null
            ? $a->reviewed_at->copy()->addMonths($a->tier === PlatformAssignment::LIGHT ? CoreRules::REVIEW_MONTHS_LIGHT : CoreRules::REVIEW_MONTHS) : null;
    }

    /**
     * Täglicher Lauf: verfallene Anträge ablehnen, versäumte Überprüfungen nach 30 Tagen sperren (die letzte
     * Rechteverwaltung nur melden) und zählen, was der Plattformbetrieb noch zu tun hat.
     *
     * @return array{expired: int, suspended: int, last: int, requests: int, unsighted: int, reviews: int}
     */
    public function run(string $operator): array
    {
        $now = Carbon::now();
        $result = ['expired' => 0, 'suspended' => 0, 'last' => 0, 'requests' => 0, 'unsighted' => 0, 'reviews' => 0];
        PlatformAssignment::query()->where('resumed_at', '<', $now->copy()->subDays(AssignmentStart::MAX_DAYS + 1))->toBase()->update(['resumed_at' => null]);   // #168
        $rows = PlatformAssignment::query()->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])
            ->where(fn ($q) => $q->where('state', RoleAssignment::REQUESTED)->orWhere('valid_until', '>', $now))->orderBy('id')->get();
        foreach ($rows as $row) {
            if ($row->state === RoleAssignment::REQUESTED) {
                $expired = ($row->valid_until <= $now || ($row->created_at !== null && $row->created_at < $now->copy()->subDays(self::REQUEST_DAYS)))
                    && $this->automatic($row, RoleAssignment::REQUESTED, 'request-expired', $operator, fn (): string => 'expired') === 'expired';
                $expired ? $result['expired']++ : $result['requests']++;

                continue;
            }
            $due = self::reviewDue($row);
            if ($due !== null && $due->copy()->addDays(CoreRules::GRACE_DAYS) <= $now) {
                $outcome = $this->automatic($row, RoleAssignment::ACTIVE, 'review-overdue', $operator, function (PlatformAssignment $a, array $access) use ($now): ?string {
                    $due = self::reviewDue($a);

                    return $due === null || $due->addDays(CoreRules::GRACE_DAYS) > $now ? null
                        : ($this->lastAdministration($a, $access) ? 'last' : 'suspended');
                });
                $result['suspended'] += $outcome === 'suspended' ? 1 : 0;
                $result['last'] += $outcome === 'last' ? 1 : 0;
            } elseif ($due !== null && $due <= $now) {
                $result['reviews']++;
            }
            if ($row->tier === PlatformAssignment::LIGHT && $row->sighted_at === null) {
                $result['unsighted']++;
            }
        }

        return $result;
    }

    /** Beendete Zuweisungen nach der Frist löschen (A4); gibt die Anzahl zurück. */
    public function purge(): int
    {
        $limit = Carbon::now()->subYears(max(1, (int) config('ident.assignments.retention_years', 5)));

        return PlatformAssignment::query()->where('ended_at', '<', $limit)->delete()
            + PlatformAssignment::query()->whereNull('ended_at')->where('valid_until', '<', $limit)->delete();
    }

    /**
     * Module, deren Stand der Plattform das Konto betrifft.
     *
     * @return list<string>
     */
    public function modulesOf(Account $account): array
    {
        /** @var list<string> $keys */
        $keys = ConnectedModule::query()->whereIn('id', PlatformAssignment::query()->where('account_id', $account->id)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->select('module_id'))->orderBy('module_key')->pluck('module_key')->all();

        return $keys;
    }

    /** @param  array<string, mixed>  $access */
    private function create(ConnectedModule $module, Account $account, string $role, DateTimeImmutable $until, Account $by, string $order, string $operator, array $access, string $tier): PlatformAssignment
    {
        $now = Carbon::now();
        $this->assertActing($by);
        $this->assertSeparation($access, $account->id, $role);
        $this->assertRole($access, $role);
        if ($by->id === $account->id) {
            $this->refuse('Niemand beantragt oder vergibt eine Plattformrolle für sich selbst (R6).');
        }
        if ($account->subject === null || $account->subject === '') {
            $this->refuse('Das Konto ist noch nicht mit der Anmeldung verknüpft.');
        }
        $this->assertUnlocked($account->id);
        if ($until <= $now || $until > $now->copy()->addMonths(CoreRules::MAX_MONTHS)) {
            $this->refuse('Plattformrollen enden in der Zukunft und gelten höchstens 12 Monate (E41, E88).');
        }
        $taken = PlatformAssignment::query()->where('module_id', $module->id)->where('account_id', $account->id)->where('role', $role)
            // eine gesperrte Rolle bekommt keine Nachfolge: sonst liesse sich die Sperre umgehen
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('state', [RoleAssignment::REQUESTED, RoleAssignment::SUSPENDED])->where('valid_until', '>', $now))
                ->orWhere(fn ($q) => $q->where('state', RoleAssignment::ACTIVE)->where('valid_until', '>', $now->copy()->addDays(self::RENEW_DAYS))))->exists();
        if ($taken) {
            $this->refuse('Dieses Konto hat die Rolle bereits, ein Antrag dafür ist offen, oder die Rolle ist gesperrt (resume). Die Nachfolge geht ab '.self::RENEW_DAYS.' Tagen vor dem Ende.');
        }
        $light = $tier === PlatformAssignment::LIGHT;

        return PlatformAssignment::query()->create([
            'module_id' => $module->id, 'account_id' => $account->id, 'role' => $role, 'tier' => $tier,
            'state' => $light ? RoleAssignment::ACTIVE : RoleAssignment::REQUESTED, 'valid_from' => $now, 'valid_until' => $until,
            'requested_by' => $by->id, 'requested_operator' => $operator, 'decided_at' => $light ? $now : null, 'reviewed_at' => $light ? $now : null,
            'order_reference' => $order, 'operator' => $operator,
        ]);
    }

    /**
     * Schritt des Planers unter Sperre; `$decide` nennt das Ergebnis (`expired`, `suspended`, `last`) oder null.
     *
     * @param  callable(PlatformAssignment, array<string, mixed>): ?string  $decide
     */
    private function automatic(PlatformAssignment $assignment, string $state, string $order, string $operator, callable $decide): ?string
    {
        return $this->within($assignment->module, [], function (array $access) use ($assignment, $state, $order, $operator, $decide): ?string {
            $a = PlatformAssignment::query()->find($assignment->id);
            $outcome = $a === null || $a->state !== $state ? null : $decide($a, $access);
            if ($a === null || $outcome === null || $outcome === 'last') {
                return $outcome;
            }
            $now = Carbon::now();
            $a->forceFill([...($outcome === 'expired' ? ['state' => RoleAssignment::REJECTED, 'decided_at' => $now, 'ended_at' => $now] : ['state' => RoleAssignment::SUSPENDED]),
                'order_reference' => $order, 'operator' => $operator])->save();
            if ($outcome === 'suspended') {
                $this->record($a, 'locked');
            }
            OperatorLog::record($operator, "platform_role.{$outcome}", null, ['assignment_id' => $a->id, 'reason' => $order]);

            return $outcome;
        });
    }

    /**
     * @param  list<string>  $states
     * @param  callable(PlatformAssignment, array<string, mixed>): void  $step
     */
    private function change(PlatformAssignment $assignment, array $states, ?Account $by, callable $step): PlatformAssignment
    {
        $accounts = $by === null ? [$assignment->account_id] : [$assignment->account_id, $by->id];

        return $this->within($assignment->module, $accounts, function (array $access) use ($assignment, $states, $by, $step): PlatformAssignment {
            if ($by !== null) {
                $this->assertActing($by);
            }
            $a = PlatformAssignment::query()->findOrFail($assignment->id);
            if (! in_array($a->state, $states, true)) {
                $this->refuse("Im Zustand «{$a->state}» geht das nicht.");
            }
            $step($a, $access);

            return $a;
        });
    }

    /**
     * Transaktion in fester Sperrreihenfolge: Manifeste (was eine Rolle darf), Konten (Sperre, Löschung), Plattformstand.
     *
     * @template T
     *
     * @param  list<string>  $accountIds
     * @param  callable(array<string, mixed>): T  $step
     * @return T
     */
    private function within(ConnectedModule $module, array $accountIds, callable $step): mixed
    {
        return DB::transaction(function () use ($module, $accountIds, $step): mixed {
            ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->sharedLock()->get(['id']);
            Account::query()->whereKey($accountIds)->orderBy('id')->lockForUpdate()->get(['id']);   // allein: die Trennung gilt über alle Module (PP5)
            $this->changes->hold(null, $module->module_key);

            return $step($this->register->current($module)->access ?? []);
        });
    }

    /**
     * Funktionstrennung (PP5, PP10) über alle Module: beantragt, wirksam, gesperrt oder vor weniger als 12 Monaten beendet.
     * Ein abgelehnter Antrag war nie eine Rolle. Die Aufrufer protokollieren die Abweisung mit dem eigenen Grund.
     *
     * @param  array<string, mixed>  $access
     */
    private function assertSeparation(array $access, string $accountId, string $role): void
    {
        $audit = $role === PlatformAudit::ROLE;
        if (! $audit && PlatformManifest::operatorRole($access) !== $role) {
            return;
        }
        $since = Carbon::now()->subMonths(PlatformAudit::KARENZ_MONTHS);
        $held = PlatformAssignment::query()->where('account_id', $accountId)->where('state', '!=', RoleAssignment::REJECTED)
            ->where('valid_until', '>', $since)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $since))->get(['module_id', 'role']);
        $conflict = $audit
            // auch frühere Fassungen: ein Modul, das seine Betriebsrolle umbenennt, hebt die Karenz nicht auf
            ? $held->contains(fn (PlatformAssignment $a): bool => ModuleAccessManifest::query()->where('module_id', $a->module_id)->whereNotNull('approved_at')->get(['access'])
                ->contains(fn (ModuleAccessManifest $m): bool => PlatformManifest::operatorRole($m->access) === $a->role))
            : $held->contains('role', PlatformAudit::ROLE);
        if ($conflict) {
            throw new ProblemException(422, 'separation_of_duties', $audit
                ? 'Wer eine Betriebsrolle hat oder in den letzten '.PlatformAudit::KARENZ_MONTHS.' Monaten hatte, erhält die Rolle «'.PlatformAudit::ROLE_LABEL.'» nicht (PP5).'
                : 'Wer die Rolle «'.PlatformAudit::ROLE_LABEL.'» hat oder in den letzten '.PlatformAudit::KARENZ_MONTHS.' Monaten hatte, erhält die Betriebsrolle nicht (PP5).');
        }
    }

    /** @param  array<string, mixed>  $access */
    private function assertRole(array $access, string $role): void
    {
        if ($role === PlatformAudit::ROLE) {
            $this->refuse('Die Rolle «'.PlatformAudit::ROLE_LABEL.'» wird erst vergeben, wenn Aufgabe und Grundlage geklärt sind (RO16, PP12).');
        }
        if (! in_array($role, PlatformManifest::roles($access), true)) {
            $this->refuse('Die Rolle ist keine Plattformrolle im freigegebenen Manifest dieses Moduls (R45).');
        }
    }

    private function assertReviewer(PlatformAssignment $a, Account $by, string $operator): void
    {
        if ($a->tier === PlatformAssignment::LIGHT) {
            $this->assertIndependent($a, $by, $operator);
        } elseif ($by->id === $a->account_id) {
            $this->refuse('Die eigene Plattformrolle überprüft oder entsperrt niemand selbst (E41).');
        }
    }

    /** Leichte Stufe: weder die begünstigte noch die vergebende Person, weder mit ihrem Konto noch mit ihrem Kürzel (FP5, FP6). */
    private function assertIndependent(PlatformAssignment $a, Account $by, string $operator): void
    {
        if ($by->id === $a->account_id || $by->id === $a->requested_by || OperatorLog::same($operator, $a->requested_operator)) {
            $this->refuse('Das muss jemand anderes tun als die begünstigte und die Person, die vergeben hat (E88, FP5, FP6).');
        }
    }

    /** @param  array<string, mixed>  $access */
    private function isGranter(ConnectedModule $module, array $access, Account $by): bool
    {
        if ($this->locked($by->id)) {
            return false;
        }
        $roles = array_column($this->entries($by, $module, $access), 'role');
        $administers = false;
        foreach ($roles as $role) {
            if (PlatformManifest::hasCategory($access, $role, CoreRules::CONTROL_CATEGORY)) {
                return false;
            }
            $administers = $administers || PlatformManifest::hasCategory($access, $role, 'access');
        }

        return $administers;
    }

    /**
     * Gibt die Zuweisung Rechteverwaltung der Plattform, und hat sie sonst kein anderes, nicht gesperrtes Konto?
     *
     * @param  array<string, mixed>  $access
     */
    private function lastAdministration(PlatformAssignment $assignment, array $access): bool
    {
        $administers = fn (string $role): bool => in_array($role, PlatformManifest::roles($access), true) && PlatformManifest::hasCategory($access, $role, 'access');
        if (! $administers($assignment->role)) {
            return false;
        }

        return $this->effective($assignment->module)->where('account_id', '!=', $assignment->account_id)
            ->whereNotIn('account_id', DB::table('account_locks')->select('account_id'))->get()
            ->doesntContain(fn (PlatformAssignment $a): bool => $administers($a->role));
    }

    /** Die Sperre eines Kontos steht nur dort im Sperrstand, wo es schon eine Rolle hatte: Gesperrte erhalten keine. */
    private function assertUnlocked(string $accountId): void
    {
        if ($this->locked($accountId)) {
            $this->refuse('Das Konto ist gesperrt und erhält keine Plattformrolle.');
        }
    }

    /** Wer handelt, braucht ein mit der Anmeldung verknüpftes, nicht gesperrtes Konto; die Befugnis belegt der Auftrag. */
    private function assertActing(Account $by): void
    {
        if ($by->subject === null || $by->subject === '' || $this->locked($by->id)) {
            $this->refuse('Das handelnde Konto (--by) ist gesperrt oder noch nicht mit der Anmeldung verknüpft.');
        }
    }

    private function locked(string $accountId): bool
    {
        return DB::table('account_locks')->where('account_id', $accountId)->exists();
    }

    /** @return Builder<PlatformAssignment> */
    private function effective(ConnectedModule $module): Builder
    {
        return $this->valid($module)->where('state', RoleAssignment::ACTIVE);
    }

    /** @return Builder<PlatformAssignment> */
    private function valid(ConnectedModule $module): Builder
    {
        $now = Carbon::now();

        return PlatformAssignment::query()->where('module_id', $module->id)->where('valid_from', '<=', $now)->where('valid_until', '>', $now);
    }

    /** Sofort in den Sperrstand der Plattform (E62). */
    private function record(PlatformAssignment $a, string $effect): void
    {
        $this->changes->record(null, 'assignment', $effect, strtolower($a->id), [$a->module->module_key]);
    }

    private function refuse(string $detail): never
    {
        throw new ProblemException(422, 'invalid_assignment', $detail);
    }
}
