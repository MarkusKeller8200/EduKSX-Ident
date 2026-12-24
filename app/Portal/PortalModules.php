<?php

namespace App\Portal;

use App\Access\OrganizationAccess;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleRole;
use Illuminate\Support\Carbon;

/**
 * Module für den Modulwechsel in der Kopfzeile (#201): wo die Person an dieser Schule heute eine Rolle hat, nach denselben
 * Regeln wie im Token (Claim Version 2 aus den Zuweisungen, sonst Version 1). Nur Schlüssel, Name und Adresse, keine Rollen
 * (Auflage D5) und kein Symbol, denn die Seiten des Portals laden nichts von fremden Adressen.
 */
final class PortalModules
{
    public function __construct(private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments) {}

    /** @return list<array{key: string, name: string, url: string}> */
    public function of(Account $account, string $organizationId): array
    {
        $membership = Membership::query()->where('account_id', $account->id)->where('organization_id', $organizationId)->where('status', Membership::CONFIRMED)->first();
        if ($membership === null || PortalRights::locked($account)) {
            return [];
        }
        $now = Carbon::now()->toDateTimeImmutable();
        $manifests = $this->access->all($organizationId);
        $version1 = ModuleRole::query()->where('membership_id', $membership->id)->distinct()->pluck('module')->all();
        $out = [];
        foreach (ConnectedModule::query()->active()->get() as $module) {
            $key = $module->module_key;
            if (isset($manifests[$key]) ? $this->assignments->entries($account, $organizationId, $manifests[$key], $now) === [] : ! in_array($key, $version1, true)) {
                continue;
            }
            $name = $module->manifest['name'] ?? null;
            $out[] = ['key' => $key, 'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 100) : $key, 'url' => rtrim($module->base_url, '/')];
        }
        usort($out, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $out;
    }
}
