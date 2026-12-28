<?php

namespace App\Access;

use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleAssignment;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Liest den Stand für die Vergabe im Modul (#183): ein Modul an einer Schule und die Angaben zu mehreren Personen in einem Zug. */
final class ModulePeople
{
    public const TRACE_MONTHS = 12;

    public function __construct(private readonly AccessRegister $register, private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments) {}

    /** Stand des Moduls an der Schule; null, wenn es dort nicht eingetragen, abgeschaltet oder ohne freigegebenes Manifest ist. */
    public function scope(ConnectedModule $module, Organization $organization): ?ModuleScope
    {
        $manifest = $module->active ? $this->register->current($module)?->access : null;
        if ($manifest === null || ! self::connected($module, $organization->id)) {
            return null;
        }
        $published = OrganizationAccess::usable($module, $this->access->published($module, $organization->id));

        $roles = $this->access->roles($organization->id);

        return new ModuleScope($module, $organization, $manifest, OrganizationAccess::withoutTransition(OrganizationAccess::apply($manifest, $published, $roles), $module, $roles), $published);
    }

    public static function connected(ConnectedModule $module, string $organizationId): bool
    {
        return DB::table('module_instance_organizations')->join('module_instances', 'module_instances.id', '=', 'module_instance_organizations.instance_id')
            ->where('module_instances.module_id', $module->id)->where('module_instance_organizations.organization_id', strtolower($organizationId))->exists();
    }

    /**
     * @param  list<string>  $accountIds
     * @return array<string, ModulePerson> Konto-ID → Angaben
     */
    public function load(ModuleScope $scope, array $accountIds): array
    {
        $now = Carbon::now();
        $ids = array_values(array_unique(array_map(strtolower(...), $accountIds)));
        $organizationId = strtolower($scope->organization->id);
        $members = Membership::query()->where('organization_id', $organizationId)->whereIn('account_id', $ids)->where('status', Membership::CONFIRMED)->pluck('account_id')->flip();
        $locks = DB::table('account_locks')->whereIn('account_id', $ids)->pluck('account_id')->flip();
        $excluded = $this->assignments->pupilsOrGuardians($organizationId, $ids);
        $functions = RoleAssignment::query()->where('organization_id', $organizationId)->whereIn('account_id', $ids)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED])->where('valid_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))->orderBy('id')->get()
            ->reject(fn (RoleAssignment $a): bool => isset($a->scopes['transition_case']))   // Rolle für ein einzelnes Kind: erfährt die Verwaltung eines Moduls nie (UT7)
            ->groupBy('account_id');
        $own = ModuleAssignment::query()->where('organization_id', $organizationId)->where('module_id', $scope->module->id)->whereIn('account_id', $ids)
            ->whereIn('state', [ModuleAssignment::REQUESTED, ...ModuleAssignment::RUNNING])->where('valid_until', '>', $now)->orderBy('role')->get()->groupBy('account_id');
        $suspensions = RoleSuspension::query()->where('organization_id', $organizationId)->where('module_id', $scope->module->id)->whereIn('account_id', $ids)
            ->whereIn('state', [RoleSuspension::REQUESTED, RoleSuspension::ACTIVE])->where('until', '>', $now)->orderBy('role')->get()->groupBy('account_id');
        $traces = DB::table('module_role_traces')->whereIn('account_id', $ids)->where('noted_on', '>=', $now->copy()->subMonths(self::TRACE_MONTHS)->toDateString())
            ->get(['account_id', 'fingerprint'])->groupBy('account_id');
        $out = [];
        foreach ($ids as $id) {
            $rows = $functions->get($id)?->all() ?? [];
            $from = [];
            foreach ($rows as $assignment) {
                foreach ($this->assignments->entriesOf($assignment, $scope->access, $excluded) as $entry) {
                    $from[(string) $entry['role']][] = $assignment;
                }
            }
            $mine = $own->get($id) ?? collect();
            $paused = $suspensions->get($id) ?? collect();
            $out[$id] = new ModulePerson($id, $members->has($id), $locks->has($id), isset($excluded[$id]),
                array_values(array_filter($rows, fn (RoleAssignment $a): bool => $a->state === RoleAssignment::ACTIVE)), $from,
                $mine->whereIn('state', ModuleAssignment::RUNNING)->keyBy('role')->all(), $mine->where('state', ModuleAssignment::REQUESTED)->keyBy('role')->all(),
                $paused->where('state', RoleSuspension::ACTIVE)->keyBy('role')->all(), $paused->where('state', RoleSuspension::REQUESTED)->keyBy('role')->all(),
                array_fill_keys(($traces->get($id) ?? collect())->pluck('fingerprint')->all(), true));
        }

        return $out;
    }

    /** Prüfwert: Hat diese Person der anderen in den letzten 12 Monaten eine Rolle vergeben (VM5)? */
    public static function grantedBy(string $organizationId, string $actorId): string
    {
        return self::fingerprint(['granted', $organizationId, $actorId]);
    }

    /** Prüfwert: Wurde diese Rolle der Person in den letzten 12 Monaten schon einmal ausgesetzt (VM10)? */
    public static function suspended(string $organizationId, string $moduleId, string $role): string
    {
        return self::fingerprint(['suspended', $organizationId, $moduleId, $role]);
    }

    /** Prüfwert der Schule: ordnet eine Spur für die Auskunft zu (VM22 f), ohne die Schule zu nennen. */
    public static function school(string $organizationId): string
    {
        return self::fingerprint(['school', $organizationId]);
    }

    /** @param  list<string>  $parts */
    private static function fingerprint(array $parts): string
    {
        return hash_hmac('sha256', implode('|', array_map(strtolower(...), $parts)), 'module-role-traces|'.config('app.key'));
    }
}
