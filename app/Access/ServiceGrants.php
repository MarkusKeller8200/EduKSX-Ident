<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Instances\ModuleInstances;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\ServiceGrant;
use DateTimeImmutable;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rechte der Dienste (#132; Plattform S2, Rollenkonzept E36, F11, F12, F14): einzige Stelle, die Einträge ändert.
 *
 * - Antrag und Bestätigung durch eine zweite Person (anderes Konto, anderes Betreiberkürzel); bei Fachrechten mit der
 *   Referenz der Freigabe durch die ADV des Moduls (E36).
 * - Immer befristet: höchstens 12 Monate, mit privilegierten Rechten (also immer im Plattformkontext) höchstens 90 Tage.
 *   Eine Verlängerung ist ein neuer Antrag; sie ersetzt damit die halbjährliche Überprüfung nach E41.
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

    public function __construct(private readonly ServiceScopes $scopes) {}

    /** @param  list<string>  $scopes */
    public function request(ConnectedModule $module, ?Organization $organization, string $name, string $subject, array $scopes, DateTimeImmutable $until, Account $by, string $order, string $operator): ServiceGrant
    {
        if (preg_match(ModuleInstances::NAME_PATTERN, $name) !== 1) {
            $this->refuse('Name des Dienstes: 2–60 Zeichen, a–z, 0–9 und Bindestrich, nur technisch, keine Namen von Personen.');
        }
        if (preg_match(self::SUBJECT_PATTERN, $subject) !== 1) {
            $this->refuse('Die Kennung des Dienstkontos (Benutzer-ID in Zitadel) fehlt oder ist ungültig.');
        }
        $scopes = array_values(array_unique($scopes));
        sort($scopes);
        $issuer = (string) config('ident.issuer');

        try {
            return DB::transaction(function () use ($module, $organization, $name, $issuer, $subject, $scopes, $until, $by, $order, $operator): ServiceGrant {
                $this->lock($module, $by);
                $grant = new ServiceGrant(['name' => $name, 'issuer' => $issuer, 'subject' => $subject, 'module_id' => $module->id,
                    'organization_id' => $organization?->id, 'scopes' => $scopes, 'state' => RoleAssignment::REQUESTED, 'valid_until' => $until,
                    'requested_by' => $by->id, 'requested_operator' => $operator, 'order_reference' => $order, 'operator' => $operator]);
                $this->assertGrantable($grant, $module);
                $this->replaceable($grant);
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
                $previous->forceFill(['state' => RoleAssignment::REVOKED, 'ended_at' => $now, 'order_reference' => $order, 'operator' => $operator])->save();
                OperatorLog::record($operator, 'service_grant.replaced', $previous->organization_id, ['grant_id' => $previous->id, 'successor' => $g->id, 'order' => $order]);
            }
            $g->forceFill(['state' => RoleAssignment::ACTIVE, 'approved_by' => $by->id, 'decided_at' => $now, 'release_reference' => $release,
                'order_reference' => $order, 'operator' => $operator])->save();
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
            $g->forceFill(['state' => RoleAssignment::ACTIVE, 'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    public function revoke(ServiceGrant $grant, string $order, string $operator): ServiceGrant
    {
        return $this->end($grant, [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED], RoleAssignment::REVOKED, $order, $operator);
    }

    /**
     * Täglicher Lauf: verfallene Anträge ablehnen, beendete nach der Frist löschen, zählen, was ansteht.
     *
     * @return array{expired: int, deleted: int, requests: int, expiring: int}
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
        $limit = $now->copy()->subYears(max(1, (int) config('ident.assignments.retention_years', 5)));

        return [
            'expired' => $expired,
            'deleted' => (int) ServiceGrant::query()->where('ended_at', '<', $limit)->delete()
                + (int) ServiceGrant::query()->whereNull('ended_at')->where('valid_until', '<', $limit)->delete(),
            'requests' => ServiceGrant::query()->where('state', RoleAssignment::REQUESTED)->count(),
            'expiring' => ServiceGrant::query()->where('state', RoleAssignment::ACTIVE)
                ->whereBetween('valid_until', [$now, $now->copy()->addDays(self::WARN_DAYS)])->count(),
        ];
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
    private function end(ServiceGrant $grant, array $states, string $state, string $order, string $operator): ServiceGrant
    {
        return $this->change($grant, $states, null, function (ServiceGrant $g) use ($state, $order, $operator): void {
            $g->forceFill(['state' => $state, 'ended_at' => Carbon::now(), 'order_reference' => $order, 'operator' => $operator])->save();
        });
    }

    /**
     * @param  list<string>  $states
     * @param  callable(ServiceGrant): void  $step
     */
    private function change(ServiceGrant $grant, array $states, ?Account $by, callable $step): ServiceGrant
    {
        return DB::transaction(function () use ($grant, $states, $by, $step): ServiceGrant {
            $this->lock($grant->module, $by);
            $g = ServiceGrant::query()->lockForUpdate()->findOrFail($grant->id);
            if (! in_array($g->state, $states, true)) {
                $this->refuse("Im Zustand «{$g->state}» geht das nicht.");
            }
            $step($g);

            return $g;
        });
    }

    /** Sperrreihenfolge wie bei den Plattformrollen: Manifeste, handelndes Konto, dann die Einträge. */
    private function lock(ConnectedModule $module, ?Account $by): void
    {
        ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->sharedLock()->get(['id']);
        if ($by === null) {
            return;
        }
        $account = Account::query()->sharedLock()->find($by->id);
        if ($account === null || $account->subject === null || $account->subject === '' || DB::table('account_locks')->where('account_id', $account->id)->exists()) {
            $this->refuse('Das handelnde Konto muss mit der Anmeldung verknüpft und darf nicht gesperrt sein.');
        }
    }

    private function refuse(string $message): never
    {
        throw new ProblemException(422, 'invalid_service_grant', $message);
    }
}
