<?php

namespace App\Passkeys;

use App\Access\ModuleRoleUpkeep;
use App\Access\OrganizationAccess;
use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\Membership;
use App\Models\OrganizationRole;
use App\Models\PasskeyPolicy;
use App\Models\RoleAssignment;
use Carbon\CarbonInterface;
use EduKSX\Core\Access\CustomRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Steht ein Konto jetzt unter der Passkey-Pflicht (#118; KONZEPT-ANMELDUNG PP1, PM2, PM4)? Reine Berechnung bei jedem
 * Token; das Ergebnis wird nirgends gespeichert oder protokolliert und nennt nie einen Grund.
 *
 * - Massgebend sind die Organisationen mit bestätigter Zugehörigkeit und die Plattformrollen; eine Pflicht genügt.
 * - Bestehende Konten: Frist ab dem späteren von Einschalten, erster Bestätigung und Ende als Lernende:r, privilegierte 7 Tage; nach dem Einschalten
 *   entstandene Konten sofort.
 * - Lernende (Rolle im Bereich `pupil`, auch gesperrt, und keine andere laufende Rolle) sind nicht betroffen: Ihren Schalter gibt
 *   es erst, wenn PL2, PL5 und PL9 erfüllbar sind. Ein Konto ohne Rolle gilt nicht als lernend (PP1).
 * - Eine Ausnahme (PP7) wirkt nur bis zu ihrem Ende, nur für die Organisationen des Entscheids und nie für privilegierte Konten.
 */
final class PasskeyDuty
{
    public const PRIVILEGED_DAYS = 7;

    public function __construct(private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments,
        private readonly PlatformAssignments $platform, private readonly ModuleRoleUpkeep $moduleRoles) {}

    public function required(Account $account): bool
    {
        $now = Carbon::now();
        $policies = PasskeyPolicy::query()->where('active', true)->get()->keyBy('scope');
        if ($policies->isEmpty()) {
            return false;
        }
        $memberships = Membership::query()->where('account_id', $account->id)->where('status', Membership::CONFIRMED)->get();
        $platformSince = $this->platform->effectiveSince($account);
        $applies = [];
        foreach ($memberships as $membership) {
            $policy = $policies->get(strtolower($membership->organization_id));
            if ($policy !== null) {
                $applies[] = [$policy, $membership->since()];
            }
        }
        if ($platformSince !== null && ($policy = $policies->get(PasskeyPolicy::PLATFORM)) !== null) {
            $applies[] = [$policy, $platformSince];
        }
        if ($applies === []) {
            return false;
        }
        $privilegedSince = $this->privilegedSince($account);
        if ($privilegedSince === null && $this->onlyPupil($account)) {
            return false;
        }
        $pupilEnded = $this->pupilEnded($account);
        $exempt = $privilegedSince === null ? self::exempt($account, $now) : [];
        foreach ($applies as [$policy, $joined]) {
            if (! in_array($policy->scope, $exempt, true) && $this->dueAt($policy, $account, $joined, $privilegedSince, $pupilEnded) <= $now) {
                return true;
            }
        }

        return false;
    }

    /** Seit wann das Konto privilegiert ist (Admin, Plattformrolle oder Modulrolle mit geschütztem Recht); null, wenn nicht. */
    public function privilegedSince(Account $account): ?CarbonInterface
    {
        $since = [$this->platform->effectiveSince($account)];
        foreach (Membership::query()->where('account_id', $account->id)->where('status', Membership::CONFIRMED)->with('moduleRoles')->get() as $membership) {
            if ($membership->org_role === 'admin') {
                $since[] = $membership->admin_since ?? $membership->since();
            }
            $manifests = null;
            foreach ($membership->moduleRoles as $role) {
                $manifests ??= $this->access->all($membership->organization_id);
                if ($this->versionOneProtected($manifests[(string) $role->getAttribute('module')] ?? null, (string) $role->getAttribute('role'))) {
                    $at = $role->getAttribute('created_at');
                    $since[] = $at instanceof CarbonInterface ? $at : $membership->since();
                }
            }
            $since[] = $this->moduleRoles->privilegedSince($account, $membership->organization_id);   // im Modul vergeben (#183)
            foreach ($this->assignments->effective($account, $membership->organization_id) as $assignment) {
                $manifests ??= $this->access->all($membership->organization_id);
                if ($assignment->function_role === 'org_admin' || $this->grantsProtected($assignment, $manifests)) {
                    $since[] = $assignment->decided_at;
                }
            }
        }
        $since = array_filter($since, fn (?CarbonInterface $at): bool => $at !== null);

        return $since === [] ? null : min($since);
    }

    /**
     * Alle Organisationen mit eingeschalteter Pflicht, denen das Konto angehört.
     *
     * @return list<string>
     */
    public function organizationsWithDuty(Account $account): array
    {
        /** @var list<string> $ids */
        $ids = PasskeyPolicy::query()->where('active', true)->whereIn('organization_id', Membership::query()->where('account_id', $account->id)
            ->where('status', Membership::CONFIRMED)->select('organization_id'))->orderBy('scope')->pluck('organization_id')->all();

        return $ids;
    }

    /**
     * Organisationen, für die eine laufende Ausnahme entschieden wurde (PP7); eine später dazugekommene zählt nicht.
     *
     * @return list<string>
     */
    public static function exempt(Account $account, Carbon $now): array
    {
        $ids = json_decode((string) DB::table('passkey_exemptions')->where('account_id', $account->id)->where('until', '>', $now)->value('organizations'), true);

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }

    private function dueAt(PasskeyPolicy $policy, Account $account, ?CarbonInterface $joined, ?CarbonInterface $privilegedSince,
        ?CarbonInterface $pupilEnded): CarbonInterface
    {
        $created = $account->getAttribute('created_at');
        if ($created instanceof Carbon && $created >= $policy->enabled_at) {
            return $policy->enabled_at;   // neues Konto (PP11)
        }
        $start = $this->latest($policy->enabled_at, $joined, $pupilEnded);
        $due = $start->copy()->addDays($policy->grace_days);
        if ($privilegedSince === null) {
            return $due;
        }
        $privileged = $this->latest($policy->enabled_at, $privilegedSince)->copy()->addDays(self::PRIVILEGED_DAYS);

        return $privileged < $due ? $privileged : $due;
    }

    private function latest(CarbonInterface $first, ?CarbonInterface ...$others): CarbonInterface
    {
        foreach ($others as $other) {
            $first = $other !== null && $other > $first ? $other : $first;
        }

        return $first;
    }

    /** Lernend: eine laufende oder gesperrte Rolle im Bereich `pupil`, keine andere laufende; privilegiert ist schon ausgeschlossen. */
    private function onlyPupil(Account $account): bool
    {
        $pupil = false;
        $now = Carbon::now();
        foreach ($this->pastAndPresent($account) as [$assignment, $isPupil]) {
            $running = $assignment->ended_at === null && $assignment->valid_from <= $now && ($assignment->valid_until === null || $assignment->valid_until > $now);
            if ($running && ! $isPupil && $assignment->state === RoleAssignment::ACTIVE) {
                return false;
            }
            $pupil = $pupil || ($running && $isPupil);
        }

        return $pupil;
    }

    /**
     * Wann das Konto zuletzt aufhörte, ausschliesslich lernend zu sein: Ab dann läuft die Frist (PP1). Endet eine Rolle im
     * Bereich `pupil` neben einer anderen Rolle, ändert das nichts.
     */
    private function pupilEnded(Account $account): ?CarbonInterface
    {
        $pupil = $other = $moments = [];
        foreach ($this->pastAndPresent($account) as [$assignment, $isPupil]) {
            $ends = array_filter([$assignment->ended_at, $assignment->valid_until], fn (?CarbonInterface $at): bool => $at !== null);
            $end = $ends === [] ? null : min($ends);
            if ($end !== null && $end <= $assignment->valid_from) {
                continue;   // nie wirksam
            }
            if ($isPupil) {
                $pupil[] = [$assignment->valid_from, $end];
                $moments[] = $end;
            } else {
                $other[] = [$assignment->valid_from, $end];
                $moments[] = $assignment->valid_from;
            }
        }
        $last = null;
        foreach ($moments as $at) {
            // unmittelbar vor diesem Zeitpunkt lernend und sonst nichts
            if ($at !== null && $at <= Carbon::now() && self::covers($pupil, $at) && ! self::covers($other, $at) && ($last === null || $at > $last)) {
                $last = $at;
            }
        }

        return $last;
    }

    /** @param  list<array{0: CarbonInterface, 1: ?CarbonInterface}>  $periods */
    private static function covers(array $periods, CarbonInterface $at): bool
    {
        foreach ($periods as [$from, $end]) {
            if ($from < $at && ($end === null || $end >= $at)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Zuweisungen, die einmal wirksam waren, mit der Angabe, ob die Grundrolle zu den Lernenden gehört.
     *
     * @return list<array{0: RoleAssignment, 1: bool}>
     */
    private function pastAndPresent(Account $account): array
    {
        $out = [];
        $parents = [];
        foreach (RoleAssignment::query()->where('account_id', $account->id)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED, RoleAssignment::REVOKED])->orderBy('id')->get() as $assignment) {
            $organizationId = $assignment->organization_id;
            // auch archivierte eigene Rollen: Sie sagen noch, was das Konto war
            $parents[$organizationId] ??= OrganizationRole::query()->where('organization_id', $organizationId)->pluck('parent', 'role_key')->all();
            /** @var array<string, string> $own */
            $own = $parents[$organizationId];
            $out[] = [$assignment, str_starts_with(CustomRole::base($assignment->function_role, $own) ?? $assignment->function_role, 'pupil.')];
        }

        return $out;
    }

    /**
     * Modulrolle der Version 1: `admin` immer; sonst nach dem Manifest, und eine dort unbekannte Rolle zählt als geschützt.
     *
     * @param  array<string, mixed>|null  $access
     */
    private function versionOneProtected(?array $access, string $role): bool
    {
        if ($role === 'admin' || $access === null) {
            return $role === 'admin';
        }

        return ! isset($access['roles'][$role]) || $this->roleProtected($access, $role);
    }

    /** @param  array<string, mixed>  $access */
    private function roleProtected(array $access, string $moduleRole): bool
    {
        foreach ((array) ($access['roles'][$moduleRole] ?? []) as $ability) {
            if (($access['abilities'][$ability]['protection'] ?? 'system') !== 'normal') {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, array<string, mixed>>  $manifests */
    private function grantsProtected(RoleAssignment $assignment, array $manifests): bool
    {
        foreach ($manifests as $access) {
            $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
            foreach (CustomRole::sources($assignment->function_role, CustomRole::of($access), CustomRole::cut($access)) as $source) {
                foreach ((array) ($mapping[$source] ?? []) as $moduleRole) {
                    if ($this->roleProtected($access, (string) $moduleRole)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
