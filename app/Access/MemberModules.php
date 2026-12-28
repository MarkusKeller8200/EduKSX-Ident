<?php

namespace App\Access;

use App\Claims\ModuleRoleClaims;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleRole;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Module, in denen eine Person an einer Organisation heute eine Rolle hat (S7, #64, #203), nach denselben Regeln wie im
 * Token: mit freigegebenem Manifest aus den wirksamen Zuweisungen (Claim Version 2), sofern die
 * Organisation bei einer Instanz des Moduls eingetragen ist, sonst aus den Modulrollen der
 * Zugehörigkeit (Version 1). Ein gesperrtes Konto erhält kein Token, darum hier keine Module.
 */
final class MemberModules
{
    public function __construct(private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments, private readonly ModuleRoleClaims $moduleRoles) {}

    /**
     * @param  Membership  $membership  bestätigte Zugehörigkeit des Kontos
     * @return list<array{module: ConnectedModule, name: string}> nach Name sortiert
     */
    public function of(Account $account, Membership $membership): array
    {
        if ($membership->status !== Membership::CONFIRMED || DB::table('account_locks')->where('account_id', $account->id)->exists()) {
            return [];
        }
        $organizationId = (string) $membership->organization_id;
        $now = Carbon::now()->toDateTimeImmutable();
        $manifests = $this->access->all($organizationId);
        $version1 = ModuleRole::query()->where('membership_id', $membership->id)->distinct()->pluck('module')->all();
        $served = DB::table('module_instance_organizations')->join('module_instances', 'module_instances.id', '=', 'module_instance_organizations.instance_id')
            ->where('module_instance_organizations.organization_id', $organizationId)->distinct()->pluck('module_instances.module_id')->all();
        $out = [];
        foreach (ConnectedModule::query()->active()->get() as $module) {
            $key = $module->module_key;
            $member = isset($manifests[$key])
                ? in_array($module->id, $served, true)
                    && ($this->assignments->entries($account, $organizationId, $manifests[$key], $now) !== [] || $this->granted($account, $module, $organizationId, $now))
                : in_array($key, $version1, true);
            if ($member) {
                $name = $module->manifest['name'] ?? null;
                $out[] = ['module' => $module, 'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 100) : $key];
            }
        }
        usort($out, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $out;
    }

    /** Zugang allein aus einer Modulzuweisung (#183)? Eine ausgesetzte Rolle zählt mit: Anmelden bleibt möglich (VM11), und die Liste verrät sie so nicht. */
    private function granted(Account $account, ConnectedModule $module, string $organizationId, DateTimeImmutable $now): bool
    {
        $current = $this->access->snapshot($module, $organizationId);
        $own = $current === null ? null : $this->moduleRoles->apply($account, $module, $organizationId, $current['access'], $current['assignable'], [], $now, false);

        return $own !== null && ($own['entries'] !== [] || $own['suspended'] !== []);
    }
}
