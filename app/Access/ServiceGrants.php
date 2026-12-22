<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Instances\ModuleInstances;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleAccessManifest;
use App\Models\Organization;
use App\Models\PlatformAssignment;
use App\Models\RoleAssignment;
use App\Models\ServiceGrant;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Rechte der Dienste (#132; Plattform S2, Rollenkonzept E36, F11, F12, F14): einzige Stelle, die Einträge ändert.
 *
 * - Antrag und Bestätigung durch eine zweite Person (anderes Konto, anderes Betreiberkürzel); bei Fachrechten mit der
 *   Referenz der Freigabe durch die ADV des Moduls (E36).
 * - Immer befristet: höchstens 12 Monate, mit privilegierten Rechten (also immer im Plattformkontext) höchstens 90 Tage.
 *   Eine Verlängerung ist ein neuer Antrag; sie ersetzt damit die halbjährliche Überprüfung nach E41.
 * - Zweck und eine verantwortliche Person mit wirksamem Zugang sind Pflicht (KONZEPT-ROLLEN §8i DT8). Verliert sie ihn,
 *   wird der Dienst nach 30 Tagen gesperrt, mit privilegierten Rechten nach 7, bei einer Sperre ihres Kontos sofort
 *   (§8h MX15).
 * - Sperre und Entzug stehen im Sperrstand des Zielmoduls wie bei Personen (DT7), mit der Kennung des Dienstkontos.
 * - Ein neuer Eintrag löst mit der Bestätigung den bisherigen ab; ein gesperrter bekommt keine Nachfolge.
 */
final class ServiceGrants
{
    public const MAX_MONTHS = 12;

    public const MAX_DAYS_PRIVILEGED = 90;

    /** Anträge ohne Entscheid verfallen. */
    public const REQUEST_DAYS = 30;

    /** So viele Tage vor dem Ende erscheint der Eintrag im Morgenbericht (API C1). */
    public const WARN_DAYS = 30;

    public const SUBJECT_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';

    /** Höchstlänge des Claims `scope` (`spec/v2/oidc-claims`). */
    public const MAX_SCOPE_LENGTH = 2000;

    /** So lange darf ein Dienst ohne wirksame verantwortliche Person weiterlaufen (MX15). */
    public const RESPONSIBLE_DAYS = 30;

    public const RESPONSIBLE_DAYS_PRIVILEGED = 7;

    public function __construct(private readonly ServiceScopes $scopes, private readonly AccessChanges $changes) {}

    /** @param  list<string>  $scopes */
    public function request(ConnectedModule $module, ?Organization $organization, string $name, string $subject, array $scopes, DateTimeImmutable $until, Account $by, string $order, string $operator, string $purpose, Account $responsible): ServiceGrant
    {
        if (preg_match(ModuleInstances::NAME_PATTERN, $name) !== 1) {
            $this->refuse('Name des Dienstes: 2–60 Zeichen, a–z, 0–9 und Bindestrich, nur technisch, keine Namen von Personen.');
        }
        if (preg_match(self::SUBJECT_PATTERN, $subject) !== 1) {
            $this->refuse('Die Kennung des Dienstkontos (Benutzer-ID in Zitadel) fehlt oder ist ungültig.');
        }
        $scopes = array_values(array_unique($scopes));
        sort($scopes);
        if (strlen(implode(' ', $scopes)) > self::MAX_SCOPE_LENGTH) {
            $this->refuse('Zu viele Scopes für ein Token (höchstens '.self::MAX_SCOPE_LENGTH.' Zeichen); den Dienst aufteilen.');
        }
        $purpose = trim($purpose);
        if (preg_match('/^[^\p{C}@]{5,200}$/u', $purpose) !== 1) {
            $this->refuse('Zweck des Dienstes: 5–200 Zeichen auf einer Zeile, keine Namen von Personen und keine Adressen (DT8).');
        }
        $issuer = (string) config('ident.issuer');

        try {
            return DB::transaction(function () use ($module, $organization, $name, $issuer, $subject, $scopes, $until, $by, $order, $operator, $purpose, $responsible): ServiceGrant {
                $this->lock($module, $by, $responsible->id);
                $grant = new ServiceGrant(['name' => $name, 'issuer' => $issuer, 'subject' => $subject, 'module_id' => $module->id,
                    'organization_id' => $organization?->id, 'scopes' => $scopes, 'state' => RoleAssignment::REQUESTED, 'valid_until' => $until,
                    'requested_by' => $by->id, 'requested_operator' => $operator, 'order_reference' => $order, 'operator' => $operator,
                    'purpose' => $purpose, 'responsible_id' => $responsible->id]);
                $this->replaceable($grant);
                $this->assertGrantable($grant, $module);
                $grant->save();

                return $grant;
            });
        } catch (UniqueConstraintViolationException) {
            $this->refuse('Für dieses Dienstkonto ist schon ein Antrag offen.');
        }
    }

    /** Bestätigen durch eine zweite Person; löst den bisherigen Eintrag des Dienstes ab. */
    public function approve(ServiceGrant $grant, Account $by, ?string $release, string $order, string $operator): ServiceGrant
    {
        return $this->change($grant, [RoleAssignment::REQUESTED], $by, function (ServiceGrant $g) use ($by, $release, $order, $operator): void {
            if ($g->requested_by === null) {
                $this->refuse('Das antragstellende Konto gibt es nicht mehr; der Antrag muss neu gestellt werden (F57).');
            }
            if ($by->id === $g->requested_by || OperatorLog::same($operator, $g->requested_operator)) {
                $this->refuse('Bestätigen muss eine zweite Person mit eigenem Konto und eigenem Kürzel (E36, F14).');
            }
            $this->assertGrantable($g, $g->module);
            $this->assertReleased($g, $release);
            $now = Carbon::now();
            $previous = $this->replaceable($g);
            if ($previous !== null) {
                $previous->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => $previous->ended_at ?? $now, 'order_reference' => $order, 'operator' => $operator])->save();
                OperatorLog::record($operator, 'service_grant.replaced', $previous->organization_id, ['grant_id' => $previous->id, 'successor' => $g->id, 'order' => $order]);
            }
            $g->forceFill(['state' => RoleAssignment::ACTIVE, 'approved_by' => $by->id, 'decided_at' => $now, 'release_reference' => $release,
                'order_reference' => $order, 'operator' => $operator])->save();
            $this->open($g);   // Sperre eines früher entzogenen Eintrags desselben Dienstkontos aufheben
        });
    }

    public function reject(ServiceGrant $grant, string $order, string $operator): ServiceGrant
    {
        return $this->end($grant, [RoleAssignment::REQUESTED], RoleAssignment::REJECTED, $order, $operator);
    }

    /** Sofort sperren; ausgestellte Tokens laufen nach höchstens 5 Minuten ab. */
    public function suspend(ServiceGrant $grant, string $order, string $operator): ServiceGrant
    {
        return $this->change($grant, [RoleAssignment::ACTIVE], null, function (ServiceGrant $g) use ($order, $operator): void {
            $g->forceFill(['state' => RoleAssignment::SUSPENDED, 'order_reference' => $order, 'operator' => $operator])->save();
            $this->close($g);
        });
    }

    /** Entsperren durch eine andere Betreiberperson als die, die gesperrt hat. */
    public function resume(ServiceGrant $grant, Account $by, string $order, string $operator): ServiceGrant
    {
        return $this->change($grant, [RoleAssignment::SUSPENDED], $by, function (ServiceGrant $g) use ($order, $operator): void {
            if (OperatorLog::same($operator, $g->operator)) {
                $this->refuse('Entsperren muss eine andere Betreiberperson als die, die gesperrt hat.');
            }
            $this->assertGrantable($g, $g->module);
            $this->assertReleased($g, $g->release_reference);
            $g->forceFill(['state' => RoleAssignment::ACTIVE, 'responsible_lost_at' => null, 'order_reference' => $order, 'operator' => $operator])->save();
            $this->open($g);
        });
    }

    /**
     * Neue verantwortliche Person (MX15). Auftrag und Kürzel stehen nur im Protokoll: `operator` bleibt die Person, die
     * zuletzt gesperrt hat, sonst liesse sich die Regel beim Entsperren umgehen.
     */
    public function assign(ServiceGrant $grant, Account $responsible, Account $by): ServiceGrant
    {
        return $this->change($grant, [RoleAssignment::REQUESTED, RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED], $by, function (ServiceGrant $g) use ($responsible): void {
            $g->responsible_id = $responsible->id;
            $this->assertResponsible($g);
            $g->forceFill(['responsible_lost_at' => null])->save();
        }, $responsible->id);
    }

    public function revoke(ServiceGrant $grant, string $order, string $operator): ServiceGrant
    {
        return $this->end($grant, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED], RoleAssignment::REVOKED, $order, $operator, true);
    }

    /**
     * Täglicher Lauf: verfallene Anträge ablehnen, Ablauf festhalten (DT5), verantwortliche Personen prüfen (MX15),
     * beendete nach der Frist löschen, zählen, was ansteht.
     *
     * @return array{expired: int, ended: int, suspended: int, deleted: int, requests: int, expiring: int, responsible: int}
     */
    public function maintain(string $operator): array
    {
        $now = Carbon::now();
        $expired = 0;
        $old = ServiceGrant::query()->where('state', RoleAssignment::REQUESTED)
            ->where(fn ($q) => $q->where('valid_until', '<=', $now)->orWhere('created_at', '<', $now->copy()->subDays(self::REQUEST_DAYS)))->orderBy('id')->get();
        foreach ($old as $grant) {
            try {
                $this->reject($grant, 'request-expired', $operator);
            } catch (ProblemException) {
                continue;   // inzwischen entschieden
            }
            OperatorLog::record($operator, 'service_grant.expired', $grant->organization_id, ['grant_id' => $grant->id]);
            $expired++;
        }
        $ended = $this->recordEnds($operator);
        $suspended = $this->checkResponsible($operator);
        $limit = $now->copy()->subYears(max(1, (int) config('ident.assignments.retention_years', 5)));

        return [
            'expired' => $expired,
            'ended' => $ended,
            'suspended' => $suspended,
            'deleted' => $this->purge($limit),
            'requests' => ServiceGrant::query()->where('state', RoleAssignment::REQUESTED)->count(),
            'expiring' => ServiceGrant::query()->where('state', RoleAssignment::ACTIVE)
                ->whereBetween('valid_until', [$now, $now->copy()->addDays(self::WARN_DAYS)])->count(),
            'responsible' => ServiceGrant::query()->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->whereNull('ended_at')
                ->whereNotNull('responsible_lost_at')->count(),
        ];
    }

    /** Ablauf einmal je Eintrag ins Sicherheitsprotokoll (DT5); der Zustand bleibt, `ended_at` hält das Ende fest. */
    private function recordEnds(string $operator): int
    {
        $count = 0;
        $over = ServiceGrant::query()->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->whereNull('ended_at')
            ->where('valid_until', '<=', Carbon::now())->orderBy('id')->get();
        foreach ($over as $grant) {
            $done = DB::transaction(function () use ($grant, $operator): bool {
                $g = ServiceGrant::query()->lockForUpdate()->find($grant->id);
                if ($g === null || $g->ended_at !== null) {
                    return false;   // inzwischen entzogen oder abgelöst
                }
                $g->forceFill(['ended_at' => $g->valid_until])->save();
                OperatorLog::record($operator, 'service_grant.ended', $g->organization_id, ['grant_id' => $g->id]);

                return true;
            });
            $count += $done ? 1 : 0;
        }

        return $count;
    }

    /** Beendete Einträge nach der Frist löschen; ihre Kennung fällt dann auch aus dem Sperrstand. */
    private function purge(Carbon $limit): int
    {
        $count = 0;
        $old = ServiceGrant::query()->with('module')->where(fn ($q) => $q->where('ended_at', '<', $limit)
            ->orWhere(fn ($open) => $open->whereNull('ended_at')->where('valid_until', '<', $limit)))->orderBy('id')->get();
        foreach ($old as $grant) {
            DB::transaction(function () use ($grant): void {
                $grant->delete();
                if (ServiceGrant::query()->where('issuer', $grant->issuer)->where('subject', $grant->subject)->doesntExist()) {
                    $this->open($grant);   // ohne Eintrag erhält das Dienstkonto ohnehin keine Rechte
                }
            });
            $count++;
        }

        return $count;
    }

    /** Verantwortliche Personen aller laufenden Einträge prüfen (MX15). */
    private function checkResponsible(string $operator): int
    {
        $count = 0;
        $live = ServiceGrant::query()->with('module')->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->whereNull('ended_at')->orderBy('id')->get();
        foreach ($live as $grant) {
            try {
                $count += $this->review($grant, $operator) ? 1 : 0;
            } catch (QueryException) {
                Log::error('ident.service_grants.review_failed', ['grant_id' => $grant->id]);   // ein Eintrag hält die übrigen nicht auf
            }
        }

        return $count;
    }

    /**
     * Verlust oder Rückkehr des Zugangs der verantwortlichen Person festhalten und den Dienst sperren, sobald die Frist
     * vorbei oder ihr Konto gesperrt ist (MX15). Läuft täglich, bei der Ausstellung ({@see usable()}) und bei der Sperre eines Kontos.
     *
     * @return bool wahr, wenn der Dienst dadurch gesperrt wurde
     */
    public function review(ServiceGrant $grant, string $operator): bool
    {
        $lost = ! $this->responsible($grant);
        if ($lost === ($grant->responsible_lost_at !== null) && ! ($grant->state === RoleAssignment::ACTIVE && $this->abandoned($grant))) {
            return false;   // Regelfall ohne Sperre
        }

        return DB::transaction(function () use ($grant, $operator): bool {
            $this->lock($grant->module, null);
            $g = ServiceGrant::query()->lockForUpdate()->find($grant->id);   // erneut lesen: eine neue Person kann inzwischen eingetragen sein
            if ($g === null || $g->ended_at !== null || ! in_array($g->state, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED], true)) {
                return false;
            }
            $lost = ! $this->responsible($g);
            if ($lost !== ($g->responsible_lost_at !== null)) {
                $g->forceFill(['responsible_lost_at' => $lost ? Carbon::now() : null])->save();
                OperatorLog::record($operator, $lost ? 'service_grant.responsible_lost' : 'service_grant.responsible_back', $g->organization_id, ['grant_id' => $g->id]);
            }
            if ($g->state !== RoleAssignment::ACTIVE || ! $this->abandoned($g)) {
                return false;
            }
            $g->forceFill(['state' => RoleAssignment::SUSPENDED, 'order_reference' => 'responsible-missing', 'operator' => $operator])->save();
            $this->close($g);
            OperatorLog::record($operator, 'service_grant.suspend', $g->organization_id, ['grant_id' => $g->id, 'reason' => 'responsible_missing']);

            return true;
        });
    }

    /**
     * Darf Ident jetzt ein Token ausstellen? Prüft die verantwortliche Person und liest den Zustand danach frisch: Eine
     * gleichzeitige Sperre, Ablösung oder ein Entzug gilt auch für diese Ausstellung. Lässt sich der Verlust nicht
     * festhalten, bleibt der Dienst innerhalb der Frist nutzbar, eine fällige Sperre wirkt trotzdem.
     */
    public function usable(ServiceGrant $grant): bool
    {
        try {
            $this->review($grant, 'system');
        } catch (QueryException) {
            Log::error('ident.service_grants.review_failed', ['grant_id' => $grant->id]);
        }
        $fresh = ServiceGrant::query()->with('module')->find($grant->id);

        return $fresh !== null && $fresh->state === RoleAssignment::ACTIVE && $fresh->ended_at === null && ! $this->abandoned($fresh);
    }

    /** Konto gesperrt: Dienste, für die es verantwortlich ist, sofort sperren. Innerhalb der Transaktion der Kontosperre. */
    public function accountLocked(Account $account): void
    {
        foreach (ServiceGrant::query()->with('module')->where('responsible_id', $account->id)->where('state', RoleAssignment::ACTIVE)->whereNull('ended_at')->orderBy('id')->get() as $grant) {
            $this->review($grant, 'system');
        }
    }

    /** Konto der verantwortlichen Person gesperrt oder Frist ohne wirksamen Zugang vorbei? */
    private function abandoned(ServiceGrant $grant): bool
    {
        if ($this->responsibleLocked($grant)) {
            return true;
        }
        if ($grant->responsible_lost_at === null) {
            return false;
        }
        $days = $this->scopes->privileged($grant->module, $grant->scopes, $grant->organization_id === null) ? self::RESPONSIBLE_DAYS_PRIVILEGED : self::RESPONSIBLE_DAYS;

        return $grant->responsible_lost_at->copy()->addDays($days) <= Carbon::now();
    }

    private function responsibleLocked(ServiceGrant $grant): bool
    {
        return $grant->responsible_id !== null && DB::table('account_locks')->where('account_id', $grant->responsible_id)->exists();
    }

    /**
     * Hat die verantwortliche Person wirksamen Zugang: verknüpft, nicht gesperrt und bestätigt in der Organisation des
     * Dienstes, im Plattformkontext mit einer laufenden Plattformrolle?
     */
    private function responsible(ServiceGrant $grant): bool
    {
        $account = $grant->responsible_id === null ? null : Account::query()->find($grant->responsible_id);
        if ($account === null || $account->subject === null || $account->subject === '' || $this->responsibleLocked($grant)) {
            return false;
        }
        $now = Carbon::now();

        return $grant->organization_id !== null
            ? Membership::query()->where('account_id', $account->id)->where('organization_id', $grant->organization_id)->where('status', Membership::CONFIRMED)->exists()
            : PlatformAssignment::query()->where('account_id', $account->id)->where('state', RoleAssignment::ACTIVE)
                ->where('valid_from', '<=', $now)->where('valid_until', '>', $now)->exists();
    }

    private function assertResponsible(ServiceGrant $grant): void
    {
        if (! $this->responsible($grant)) {
            $this->refuse('Der Dienst braucht eine verantwortliche Person mit wirksamem Zugang: Konto verknüpft, nicht gesperrt und in dieser Organisation bestätigt, für die Plattform mit Plattformrolle (DT8, MX15).');
        }
    }

    /** Sperre bzw. Entzug in den Sperrstand des Zielmoduls (DT7); `ref` ist die Kennung des Dienstkontos. */
    private function close(ServiceGrant $grant): void
    {
        if (! $this->closed($grant)) {
            $this->changes->record($grant->organization_id, 'account', 'locked', $grant->subject, [$grant->module->module_key]);
        }
    }

    private function open(ServiceGrant $grant): void
    {
        if ($this->closed($grant)) {
            $this->changes->record($grant->organization_id, 'account', 'unlocked', $grant->subject, [$grant->module->module_key]);
        }
    }

    private function closed(ServiceGrant $grant): bool
    {
        $platform = $grant->organization_id === null;

        return DB::table($platform ? 'platform_access_changes' : 'access_changes')
            ->when(! $platform, fn ($q) => $q->where('organization_id', strtolower((string) $grant->organization_id)))
            ->where('module', $grant->module->module_key)->where('kind', 'account')->where('ref', $grant->subject)
            ->orderByDesc('security_version')->value('effect') === 'locked';
    }

    private function assertGrantable(ServiceGrant $grant, ConnectedModule $module): void
    {
        $platform = $grant->organization_id === null;
        if (! $module->active) {
            $this->refuse('Das Zielmodul ist abgeschaltet.');
        }
        if (! $this->scopes->reaches($module, $grant->organization_id)) {
            $this->refuse($platform ? 'Im Plattformkontext muss das Zielmodul genau eine eingetragene Instanz haben; das Token gälte sonst bei allen.'
                : 'Die Organisation ist keiner Instanz des Zielmoduls zugeordnet (ident:instance assign).');
        }
        $refused = array_values(array_diff($grant->scopes, $this->scopes->allowed($module, $grant->scopes, $platform)));
        if ($grant->scopes === [] || $refused !== []) {
            $this->refuse('Mindestens ein Scope nötig; für Dienste nicht zulässig: '.($refused === [] ? 'keiner genannt' : implode(', ', $refused))
                .'. Der Steckbrief muss ihn anbieten (scopes_offered) und das freigegebene Manifest das Recht für Dienste zulassen (actors), ohne erhöhten Schutz.');
        }
        $now = Carbon::now();
        $privileged = $this->scopes->privileged($module, $grant->scopes, $platform);
        if ($grant->valid_until <= $now || $grant->valid_until > self::latestEnd($grant, $privileged)) {
            $this->refuse('Der Eintrag endet in der Zukunft und gilt höchstens '.($privileged ? self::MAX_DAYS_PRIVILEGED.' Tage (privilegierte Rechte, API C1).' : self::MAX_MONTHS.' Monate (F11).'));
        }
        if (Account::query()->where('issuer', $grant->issuer)->where('subject', $grant->subject)->exists()) {
            $this->refuse('Die Kennung gehört zum Konto einer Person; ein Dienst braucht ein eigenes Dienstkonto (E60).');
        }
        if ($grant->purpose === null) {
            $this->refuse('Der Eintrag nennt keinen Zweck; bitte neu beantragen (DT8).');
        }
        $this->assertResponsible($grant);
    }

    /** Spätestes Ende, gerechnet ab dem Antrag. */
    public static function latestEnd(ServiceGrant $grant, bool $privileged): Carbon
    {
        $from = $grant->created_at?->copy() ?? Carbon::now();

        return $privileged ? $from->addDays(self::MAX_DAYS_PRIVILEGED) : $from->addMonths(self::MAX_MONTHS);
    }

    private function assertReleased(ServiceGrant $grant, ?string $release): void
    {
        if ($release === null && $this->scopes->needsRelease($grant->module, $grant->scopes, $grant->organization_id === null)) {
            $this->refuse('Der Dienst erhält mehr als technische Rechte: --release=<Referenz der Freigabe durch die ADV des Moduls> bei der Bestätigung nötig (E36).');
        }
    }

    /**
     * Laufender Eintrag desselben Dienstkontos, den der neue ablöst (auch ein abgelaufener, der noch auf `active`
     * steht). Nie ein gesperrter und nie einer mit anderem Ziel: je Ziel ein eigenes Dienstkonto.
     */
    private function replaceable(ServiceGrant $grant): ?ServiceGrant
    {
        $live = ServiceGrant::query()->where('issuer', $grant->issuer)->where('subject', $grant->subject)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->lockForUpdate()->first();
        if ($live?->state === RoleAssignment::SUSPENDED) {
            $this->refuse('Der Dienst ist gesperrt; zuerst entsperren (resume) oder entziehen (revoke).');
        }
        if ($live !== null && ($live->module_id !== $grant->module_id || $live->organization_id !== $grant->organization_id)) {
            $this->refuse('Dieses Dienstkonto hat schon Rechte für ein anderes Ziel; je Modul und Organisation ein eigenes Dienstkonto verwenden.');
        }

        return $live;
    }

    /** @param  list<string>  $states */
    private function end(ServiceGrant $grant, array $states, string $state, string $order, string $operator, bool $close = false): ServiceGrant
    {
        return $this->change($grant, $states, null, function (ServiceGrant $g) use ($state, $order, $operator, $close): void {
            $g->forceFill(['state' => $state, 'ended_at' => $g->ended_at ?? Carbon::now(), 'order_reference' => $order, 'operator' => $operator])->save();
            if ($close) {
                $this->close($g);
            }
        });
    }

    /**
     * @param  list<string>  $states
     * @param  callable(ServiceGrant): void  $step
     */
    private function change(ServiceGrant $grant, array $states, ?Account $by, callable $step, ?string $responsible = null): ServiceGrant
    {
        return DB::transaction(function () use ($grant, $states, $by, $step, $responsible): ServiceGrant {
            // auch das Konto der verantwortlichen Person: seine Sperre und dieser Schritt laufen nacheinander (MX15)
            $this->lock($grant->module, $by, $responsible ?? ServiceGrant::query()->whereKey($grant->id)->value('responsible_id'));
            $g = ServiceGrant::query()->lockForUpdate()->findOrFail($grant->id);
            if (! in_array($g->state, $states, true)) {
                $this->refuse("Im Zustand «{$g->state}» geht das nicht.");
            }
            $step($g);

            return $g;
        });
    }

    /** Sperrreihenfolge wie bei den Plattformrollen: Manifeste, handelndes Konto, dann die Einträge. */
    private function lock(ConnectedModule $module, ?Account $by, ?string $responsible = null): void
    {
        ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->sharedLock()->get(['id']);
        $accounts = Account::query()->whereKey(array_values(array_unique(array_filter([$by?->id, $responsible]))))->orderBy('id')->sharedLock()->get()->keyBy('id');
        if ($by === null) {
            return;
        }
        $account = $accounts->get($by->id);
        if ($account === null || $account->subject === null || $account->subject === '' || DB::table('account_locks')->where('account_id', $account->id)->exists()) {
            $this->refuse('Das handelnde Konto muss mit der Anmeldung verknüpft und darf nicht gesperrt sein.');
        }
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_service_grant', $message);
    }
}
