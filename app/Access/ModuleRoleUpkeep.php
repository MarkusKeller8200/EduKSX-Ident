<?php

namespace App\Access;

use App\Models\AccessConfiguration;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use App\Models\ModuleAssignment;
use App\Models\Organization;
use App\Models\RoleSuspension;
use Carbon\CarbonInterface;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Was bei Modulzuweisungen und Aussetzungen von selbst geschieht (#183; KONZEPT-ROLLEN §8m VM3, VM6, VM14): enden mit der
 * Zugehörigkeit, dem Modul, der Kennzeichnung oder der Freigabe der Schule, ruhen bei neuen weitreichenden Rechten,
 * ablaufen und nach Frist aus dem Bestand fallen. Frist, Freigabe, Kennzeichnung und Zugehörigkeit prüft auch jedes Token
 * selbst; wird jemand als Lernende oder Erziehungsberechtigte geführt, wirkt das mit dem nächsten Lauf (5 Minuten).
 */
final class ModuleRoleUpkeep
{
    /** Offene Anträge verfallen, beendete Zeilen und gesichtete Schritte fallen weg nach so vielen Tagen (VM14). */
    public const REQUEST_DAYS = 90;

    public const KEEP_DAYS = 30;

    /** Ungesichtete Schritte nennen Personen höchstens so viele Monate. */
    public const ACT_MONTHS = 12;

    public function __construct(private readonly ModulePeople $people, private readonly ModuleRoles $roles, private readonly AccessChanges $changes) {}

    /**
     * Ein Modul an einer Schule mit dem geltenden Stand abgleichen, nach jeder neuen Freigabe und alle 5 Minuten. Gibt die
     * Anzahl geänderter Zeilen zurück.
     */
    public function reconcile(ConnectedModule $module, Organization $organization): int
    {
        return DB::transaction(function () use ($module, $organization): int {
            ModuleAccessManifest::query()->where('module_id', $module->id)->orderBy('id')->sharedLock()->get(['id']);
            $this->changes->hold(strtolower($organization->id), $module->module_key);
            $key = ['organization_id' => $organization->id, 'module_id' => $module->id];
            $assignments = ModuleAssignment::query()->where($key)->whereIn('state', [ModuleAssignment::REQUESTED, ...ModuleAssignment::RUNNING])->orderBy('id')->get();
            $suspensions = RoleSuspension::query()->where($key)->whereIn('state', [RoleSuspension::REQUESTED, RoleSuspension::ACTIVE])->orderBy('id')->get();
            if ($assignments->isEmpty() && $suspensions->isEmpty()) {
                return 0;
            }
            $scope = $this->people->scope($module, $organization);
            $connected = ModulePeople::connected($module, $organization->id);
            $people = $scope === null ? [] : $this->people->load($scope, [...array_values($assignments->pluck('account_id')->all()), ...array_values($assignments->pluck('granted_by')->filter()->all()),
                ...array_values($suspensions->pluck('account_id')->all()), ...array_values($suspensions->pluck('suspended_by')->filter()->all())]);
            $changed = 0;
            foreach ($assignments as $row) {
                $reason = $this->assignmentEnds($connected, $scope, $people, $row);
                if ($reason !== null) {
                    $this->roles->finish($row, $reason, $module->module_key);
                } elseif ($scope !== null && $row->state === ModuleAssignment::ACTIVE && ! $row->second_person && $scope->needsSecond($row->role)) {
                    $this->roles->renewToken($row, $module->module_key);   // ruht bis zur Bestätigung (VM3)
                    $row->forceFill(['state' => ModuleAssignment::RESTING])->save();
                    $reason = 'resting';
                } else {
                    continue;
                }
                $this->log($module, $organization, $reason === 'resting' ? 'rested' : 'ended', $row->account_id, $row->role, $reason);
                $changed++;
            }
            foreach ($suspensions as $row) {
                $reason = $this->suspensionEnds($scope, $people, $row);
                if ($reason !== null) {
                    $row->forceFill(['state' => $row->state === RoleSuspension::ACTIVE ? RoleSuspension::ENDED : RoleSuspension::REJECTED, 'ended_at' => Carbon::now(), 'end_reason' => $reason])->save();
                    $this->log($module, $organization, 'suspension_ended', $row->account_id, $row->role, $reason);
                    $changed++;
                }
            }

            return $changed;
        });
    }

    /**
     * Sperrstand jedes Moduls der Schule sperren, bevor eine Zugehörigkeit und ihre Zuweisungen enden: dieselbe Reihenfolge
     * wie bei jedem Schritt. Eine gleichzeitige Vergabe wartet und sieht danach das Ende.
     */
    public function holdSchool(string $organizationId): void
    {
        foreach (ConnectedModule::query()->whereIn('id', DB::table('module_instances')->join('module_instance_organizations', 'module_instance_organizations.instance_id', '=', 'module_instances.id')
            ->where('module_instance_organizations.organization_id', strtolower($organizationId))->select('module_instances.module_id'))->orderBy('module_key')->pluck('module_key') as $key) {
            $this->changes->hold(strtolower($organizationId), $key);
        }
    }

    /** Zugehörigkeit zur Schule endet: alles des Kontos an dieser Schule endet mit (VM6). Innerhalb der Transaktion des Aufrufers, nach {@see holdSchool()}. */
    public function endMembership(string $accountId, string $organizationId): void
    {
        $open = [
            ...ModuleAssignment::query()->with(['module', 'organization'])->where(['account_id' => $accountId, 'organization_id' => $organizationId])
                ->whereIn('state', [ModuleAssignment::REQUESTED, ...ModuleAssignment::RUNNING])->orderBy('id')->lockForUpdate()->get()->all(),
            ...RoleSuspension::query()->with(['module', 'organization'])->where(['account_id' => $accountId, 'organization_id' => $organizationId])
                ->whereIn('state', [RoleSuspension::REQUESTED, RoleSuspension::ACTIVE])->orderBy('id')->lockForUpdate()->get()->all(),
        ];
        foreach ($open as $row) {
            if ($row instanceof ModuleAssignment) {
                $this->roles->finish($row, 'membership_ended', $row->module->module_key);
            } else {
                $row->forceFill(['state' => $row->state === RoleSuspension::ACTIVE ? RoleSuspension::ENDED : RoleSuspension::REJECTED, 'ended_at' => Carbon::now(), 'end_reason' => 'membership_ended'])->save();
            }
            $this->log($row->module, $row->organization, $row instanceof ModuleAssignment ? 'ended' : 'suspension_ended', $accountId, $row->role, 'membership_ended');
        }
    }

    /**
     * Regelmässiger Lauf: alle Module und Schulen mit offenen Zeilen abgleichen, Fristen anwenden.
     *
     * @return array{changed: int, deleted: int}
     */
    public function maintain(): array
    {
        $pairs = DB::table('module_assignments')->whereIn('state', [ModuleAssignment::REQUESTED, ...ModuleAssignment::RUNNING])->select('module_id', 'organization_id')
            ->union(DB::table('role_suspensions')->whereIn('state', [RoleSuspension::REQUESTED, RoleSuspension::ACTIVE])->select('module_id', 'organization_id'))->get();
        $changed = 0;
        foreach ($pairs->sortBy(fn (object $p): string => $p->organization_id.$p->module_id) as $pair) {
            $module = ConnectedModule::query()->whereKey($pair->module_id)->first();
            $organization = Organization::query()->whereKey($pair->organization_id)->first();
            if ($module !== null && $organization !== null) {
                $changed += $this->reconcile($module, $organization);
            }
        }
        $limit = Carbon::now()->subDays(self::KEEP_DAYS);
        $deleted = ModuleAssignment::query()->where('ended_at', '<', $limit)->delete() + RoleSuspension::query()->where('ended_at', '<', $limit)->delete()
            + DB::table('module_role_acts')->where('sighted_at', '<', $limit)->delete()
            + DB::table('module_role_traces')->where('noted_on', '<', Carbon::now()->subMonths(ModulePeople::TRACE_MONTHS)->toDateString())->delete()
            + DB::table('module_role_steps')->where('created_at', '<', Carbon::now()->subDay())->delete()
            + ModuleSessions::prune();
        // nie gesichtet: nach 12 Monaten ohne Personen, der Schritt sperrt die Vergabe weiter (VM13)
        DB::table('module_role_acts')->whereNull('sighted_at')->whereNotNull('account_id')->where('created_at', '<', Carbon::now()->subMonths(self::ACT_MONTHS))
            ->update(['account_id' => null, 'actor_id' => null]);

        return ['changed' => $changed, 'deleted' => $deleted];
    }

    /**
     * Konten mit einer Modulzuweisung für das Modul an der Schule (VM2): Auch eine ruhende zählt, denn Ruhen ist wie
     * Sperren kein Ende (MX13).
     *
     * @param  list<string>  $accountIds
     * @return array<string, true>
     */
    public static function assigned(string $organizationId, string $moduleId, array $accountIds): array
    {
        return array_fill_keys(ModuleAssignment::query()->where('organization_id', strtolower($organizationId))->where('module_id', $moduleId)->whereIn('account_id', $accountIds)
            ->whereIn('state', ModuleAssignment::RUNNING)->where('valid_until', '>', Carbon::now())->distinct()->pluck('account_id')->all(), true);
    }

    /**
     * Module, in denen das Konto eine laufende Modulzuweisung hat: Schule → Modulschlüssel (Sperrstand, A10).
     *
     * @return array<string, list<string>>
     */
    public static function modulesOf(Account $account): array
    {
        $out = [];
        foreach (ModuleAssignment::query()->with('module')->where('account_id', $account->id)->whereIn('state', ModuleAssignment::RUNNING)->get() as $row) {
            $out[strtolower($row->organization_id)][] = $row->module->module_key;
        }

        return array_map(fn (array $modules): array => array_values(array_unique($modules)), $out);
    }

    /**
     * Seit wann die Person im Modul weitreichend handeln kann, für die Passkey-Pflicht (PP1): Recht zu vergeben oder eine
     * Modulzuweisung mit geschützten Rechten. Null, wenn nicht.
     */
    public function privilegedSince(Account $account, string $organizationId): ?CarbonInterface
    {
        if (! AssignableRoles::enabled()) {
            return null;
        }
        $since = [];
        $organization = null;
        // läuft bei jedem Token: nur Module, für die die Schule etwas freigegeben hat
        $released = AccessConfiguration::query()->where('organization_id', strtolower($organizationId))->where('state', AccessConfiguration::PUBLISHED)->whereNotNull('assignable_release')->pluck('module_id')->all();
        foreach ($released === [] ? [] : ConnectedModule::query()->active()->whereKey($released)->get() as $module) {
            $scope = $this->people->scope($module, $organization ??= Organization::query()->findOrFail($organizationId));
            if ($scope === null || $scope->assignable() === []) {
                continue;
            }
            $person = $this->people->load($scope, [$account->id])[strtolower($account->id)];
            $since[] = $person->granting($scope)?->decided_at;
            foreach ($person->running as $row) {
                $since[] = $row->state === ModuleAssignment::ACTIVE && $scope->needsSecond($row->role) ? $row->valid_from : null;
            }
        }
        $since = array_filter($since);

        return $since === [] ? null : min($since);
    }

    /** @param  array<string, ModulePerson>  $people */
    private function assignmentEnds(bool $connected, ?ModuleScope $scope, array $people, ModuleAssignment $row): ?string
    {
        $person = $people[strtolower($row->account_id)] ?? null;
        $request = $row->state === ModuleAssignment::REQUESTED;

        return match (true) {
            $row->valid_until <= Carbon::now() => 'expired',
            $request && $row->created_at < Carbon::now()->subDays(self::REQUEST_DAYS) => 'request_expired',
            ! $connected => 'module_ended',
            $scope === null || $person === null => null,   // Modul abgeschaltet oder ohne Manifest: gibt schon jetzt kein Recht, kann aber wiederkommen
            ! in_array($row->role, $scope->assignable(), true) => 'release_ended',
            ! $person->member => 'membership_ended',
            $person->excluded => 'not_eligible',
            $request && self::requesterLost($scope, $people, $row->granted_by) => 'requester_lost_right',
            default => null,
        };
    }

    /** @param  array<string, ModulePerson>  $people */
    private function suspensionEnds(?ModuleScope $scope, array $people, RoleSuspension $row): ?string
    {
        $request = $row->state === RoleSuspension::REQUESTED;

        return match (true) {
            $row->until <= Carbon::now() => 'expired',
            $request && $row->created_at < Carbon::now()->subDays(self::REQUEST_DAYS) => 'request_expired',
            // eine laufende Aussetzung endet nie, weil sich Modul, Manifest oder Freigabe ändern: Sonst wirkte die Rolle unbemerkt wieder
            ! $request || $scope === null => null,
            ! $scope->suspendable($row->role) => 'not_suspendable',
            self::requesterLost($scope, $people, $row->suspended_by) => 'requester_lost_right',
            default => null,
        };
    }

    /** @param  array<string, ModulePerson>  $people */
    private static function requesterLost(ModuleScope $scope, array $people, ?string $requester): bool
    {
        return $requester === null || ($people[strtolower($requester)] ?? null)?->granting($scope) === null;
    }

    private function log(ConnectedModule $module, Organization $organization, string $kind, string $personId, string $role, string $cause): void
    {
        SecurityLog::step("ident.module_role.{$kind}", ['type' => 'account', 'id' => $personId], 'ok', $organization->id,
            ['module' => $module->module_key, 'role' => $role, 'cause' => $cause], null, Actor::system());
    }
}
