<?php

namespace App\Passkeys;

use App\Access\OrganizationAccess;
use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\Membership;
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
 * - Bestehende Konten: Frist ab dem späteren von Einschalten und Beitritt, privilegierte 7 Tage; nach dem Einschalten
 *   entstandene Konten sofort.
 * - Lernende (alle laufenden Rollen im Bereich `pupil`, keine Verwaltungsrolle) sind nicht betroffen: Ihren Schalter gibt
 *   es erst, wenn PL2, PL5 und PL9 erfüllbar sind. Ein Konto ohne Rolle gilt nicht als lernend (PP1).
 * - Eine Ausnahme (PP7) wirkt nur bis zu ihrem Ende und nie für privilegierte Konten.
 */
final class PasskeyDuty
{
    public const PRIVILEGED_DAYS = 7;

    public function __construct(private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments,
        private readonly PlatformAssignments $platform) {}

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
                $applies[] = [$policy, $membership->created_at];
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
        $due = false;
        foreach ($applies as [$policy, $joined]) {
            $due = $due || $this->dueAt($policy, $account, $joined, $privilegedSince) <= $now;
        }

        return $due && ($privilegedSince !== null || ! self::exempt($account, $now));
    }

    /** Seit wann das Konto privilegiert ist (Admin, Plattformrolle oder Modulrolle mit geschütztem Recht); null, wenn nicht. */
    public function privilegedSince(Account $account): ?CarbonInterface
    {
        $since = [$this->platform->effectiveSince($account)];
        foreach (Membership::query()->where('account_id', $account->id)->where('status', Membership::CONFIRMED)->get() as $membership) {
            if ($membership->org_role === 'admin') {
                $since[] = $membership->created_at;
            }
            $manifests = null;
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

    public static function exempt(Account $account, Carbon $now): bool
    {
        return DB::table('passkey_exemptions')->where('account_id', $account->id)->where('until', '>', $now)->exists();
    }

    private function dueAt(PasskeyPolicy $policy, Account $account, ?CarbonInterface $joined, ?CarbonInterface $privilegedSince): CarbonInterface
    {
        $created = $account->getAttribute('created_at');
        if ($created instanceof Carbon && $created >= $policy->enabled_at) {
            return $policy->enabled_at;   // neues Konto (PP11)
        }
        // endet die Zeit als Lernende:r, beginnt die Frist mit dem ersten Ende (PP1); spätere Wechsel verlängern nicht
        $pupilEnded = RoleAssignment::query()->where('account_id', $account->id)->where('function_role', 'like', 'pupil.%')
            ->whereNotNull('ended_at')->orderBy('ended_at')->first()?->ended_at;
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

    private function onlyPupil(Account $account): bool
    {
        $roles = [];
        foreach (Membership::query()->where('account_id', $account->id)->where('status', Membership::CONFIRMED)->with('moduleRoles')->get() as $membership) {
            if ($membership->moduleRoles->isNotEmpty()) {
                return false;   // Modulrollen der Version 1 gehen an Mitarbeitende
            }
            $own = $this->access->roles($membership->organization_id);
            foreach ($this->assignments->effective($account, $membership->organization_id) as $assignment) {
                $roles[] = CustomRole::base($assignment->function_role, $own) ?? $assignment->function_role;
            }
        }

        return $roles !== [] && array_filter($roles, fn (string $role): bool => ! str_starts_with($role, 'pupil.')) === [];
    }

    /** @param  array<string, array<string, mixed>>  $manifests */
    private function grantsProtected(RoleAssignment $assignment, array $manifests): bool
    {
        foreach ($manifests as $access) {
            $mapping = is_array($access['function_roles'] ?? null) ? $access['function_roles'] : [];
            foreach (CustomRole::sources($assignment->function_role, CustomRole::of($access), CustomRole::cut($access)) as $source) {
                foreach ((array) ($mapping[$source] ?? []) as $moduleRole) {
                    foreach ((array) ($access['roles'][$moduleRole] ?? []) as $ability) {
                        if (($access['abilities'][$ability]['protection'] ?? 'system') !== 'normal') {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }
}
