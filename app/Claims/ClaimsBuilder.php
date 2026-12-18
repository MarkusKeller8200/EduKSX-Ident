<?php

namespace App\Claims;

use App\Models\Account;
use App\Models\Membership;

/**
 * Plattform-Claims nach spec/v1/oidc-claims.schema.json: nur bestätigte Mitgliedschaften; Modulrollen je Modulschlüssel.
 * Zugehörigkeiten ohne (noch vorhandene) Organisation fehlen im Token.
 * Ohne Bestätigung: `eduksx_orgs` leer, `eduksx_roles` leeres Objekt – das Modul zeigt «Zugang wartet auf Bestätigung».
 */
final class ClaimsBuilder
{
    /**
     * Claims ohne Konto (#82): keine Organisation, keine Rollen.
     *
     * @return array{eduksx_orgs: list<array{id: string, name: string, role: string}>, eduksx_roles: object}
     */
    public static function empty(): array
    {
        return ['eduksx_orgs' => [], 'eduksx_roles' => (object) []];
    }

    /** @return array{eduksx_orgs: list<array{id: string, name: string, role: string}>, eduksx_roles: object} */
    public function forAccount(Account $account): array
    {
        $memberships = $account->memberships()->where('status', Membership::CONFIRMED)
            ->whereHas('organization')->with(['organization', 'moduleRoles'])->get();
        $orgs = [];
        $roles = [];
        foreach ($memberships as $m) {
            $organization = $m->organization;
            if ($organization === null) {
                continue;   // ohne Organisation keine Zugehörigkeit und keine Rollen im Token (#25)
            }
            $orgs[] = ['id' => $organization->id, 'name' => $organization->name, 'role' => $m->org_role];
            foreach ($m->moduleRoles as $r) {
                $roles[$r->module][] = $r->role;
            }
        }
        $roles = array_map(fn (array $r) => array_values(array_unique($r)), $roles);
        ksort($roles);

        return ['eduksx_orgs' => $orgs, 'eduksx_roles' => (object) $roles];
    }
}
