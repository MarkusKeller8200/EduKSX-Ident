<?php

namespace App\Claims;

use App\Access\AccessRegister;
use App\Access\OrganizationAccess;
use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleAccessManifest;
use DateTimeImmutable;
use EduKSX\Core\Access\InvalidRoleClaim;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Access\RoleClaim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Claim `eduksx_roles` Version 2 (#36, Rollenkonzept «Claim und Entzug», E22, E23, E45; `spec/v2/oidc-claims`):
 *
 * - nur für ein Modul mit freigegebenem Berechtigungsmanifest; alle anderen erhalten weiterhin Version 1, nie beide
 *   im selben Token (Auflage A9),
 * - genau ein Modul (aus der Client-ID der Anmeldung) und genau eine Organisation; das Modul muss für sie eingetragen
 *   sein (Zuordnung einer Instanz, #91) und die Person muss bestätigt dazugehören (Auflage A8). Sonst kein
 *   `eduksx_roles`: verweigern statt raten,
 * - Einträge aus den wirksamen Zuweisungen, aufgelöst mit dem Baustein des Core (R44); `pupil` und `relation` stehen
 *   nie im Token (E45),
 * - `eduksx_orgs` nur als Auswahl der Organisationen, in denen das Modul eingetragen ist, ohne `role` (A8).
 *
 * Vor der Ausgabe liest der Baustein des Core den Claim wie ein Modul (`RoleClaim::read`); besteht er das nicht,
 * gibt Ident keine Rollen aus.
 */
final class RoleClaimBuilder
{
    public function __construct(private readonly AccessRegister $register, private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments,
        private readonly PlatformAssignments $platform) {}

    /** Gilt für das Modul der Claim Version 2? */
    public function manifestFor(ConnectedModule $module): ?ModuleAccessManifest
    {
        return $module->active ? $this->register->current($module) : null;
    }

    /**
     * @param  list<string>  $requested  angeforderte Organisationen (aus den Scopes der Anmeldung)
     * @return array{eduksx_orgs: list<array{id: string, name: string}>, eduksx_roles?: array<string, mixed>}
     */
    public function build(Account $account, ConnectedModule $module, array $requested, DateTimeImmutable $now): array
    {
        $orgs = $this->organizations($account, $module);
        $out = ['eduksx_orgs' => array_values($orgs)];
        $organizationId = $this->choose(array_keys($orgs), $requested);
        if ($organizationId === null) {
            return $out;
        }
        $current = $this->access->snapshot($module, $organizationId);
        if ($current === null) {
            return $out;
        }
        $roles = [
            'organization_id' => $organizationId,
            'version' => $current['version'],
            'actor' => RoleClaim::PERSON,
            'modules' => [$module->module_key => $this->assignments->entries($account, $organizationId, $current['access'], $now)],
        ];
        if (! $this->selfCheck($account, $module, $out['eduksx_orgs'], $roles, $now)) {
            return $out;
        }
        $out['eduksx_roles'] = $roles;

        return $out;
    }

    /**
     * Claim `eduksx_platform` (E61, R45): eigener Kontext ohne Organisation, nur für das Modul der Anmeldung und nur,
     * wenn das Konto dort eine wirksame Plattformrolle hat.
     *
     * @return ?array<string, mixed>
     */
    public function platform(Account $account, ConnectedModule $module, DateTimeImmutable $now): ?array
    {
        $manifest = $this->manifestFor($module);
        $entries = $manifest === null ? [] : $this->platform->entries($account, $module, $manifest->access);
        if ($manifest === null || $entries === []) {
            return null;
        }
        $claim = ['version' => $manifest->fingerprint, 'actor' => RoleClaim::PERSON, 'modules' => [$module->module_key => $entries]];
        try {
            PlatformClaim::read([...self::token($account, $module, $now), 'eduksx_platform' => $claim], $module->module_key, $module->module_key, $now);
        } catch (InvalidRoleClaim) {
            Log::error('ident.claims.platform_invalid', ['module' => $module->module_key]);

            return null;
        }

        return $claim;
    }

    /**
     * Bestätigte Organisationen der Person, in denen das Modul eingetragen ist: ID → Auswahl.
     *
     * @return array<string, array{id: string, name: string}>
     */
    private function organizations(Account $account, ConnectedModule $module): array
    {
        $rows = DB::table('memberships')
            ->join('organizations', 'organizations.id', '=', 'memberships.organization_id')
            ->join('module_instance_organizations', 'module_instance_organizations.organization_id', '=', 'organizations.id')
            ->join('module_instances', 'module_instances.id', '=', 'module_instance_organizations.instance_id')
            ->where('memberships.account_id', $account->id)->where('memberships.status', Membership::CONFIRMED)
            ->where('module_instances.module_id', $module->id)
            ->distinct()->orderBy('organizations.id')->get(['organizations.id', 'organizations.name']);
        $out = [];
        foreach ($rows as $row) {
            $id = strtolower((string) $row->id);
            $out[$id] = ['id' => $id, 'name' => (string) $row->name];
        }

        return $out;
    }

    /**
     * Genau eine Organisation: die angeforderte, wenn sie zur Auswahl gehört; ohne Anforderung nur, wenn es genau eine
     * gibt. Mehrere angeforderte oder eine fremde: keine (E23).
     *
     * @param  list<string>  $available
     * @param  list<string>  $requested
     */
    private function choose(array $available, array $requested): ?string
    {
        $requested = array_values(array_unique(array_map('strtolower', $requested)));
        if (count($requested) > 1) {
            return null;
        }
        if (count($requested) === 1) {
            return in_array($requested[0], $available, true) ? $requested[0] : null;
        }

        return count($available) === 1 ? $available[0] : null;
    }

    /**
     * @param  list<array{id: string, name: string}>  $orgs
     * @param  array<string, mixed>  $roles
     */
    private function selfCheck(Account $account, ConnectedModule $module, array $orgs, array $roles, DateTimeImmutable $now): bool
    {
        $claims = [...self::token($account, $module, $now), 'eduksx_orgs' => $orgs, 'eduksx_roles' => $roles];
        try {
            RoleClaim::read($claims, $module->module_key, (string) $roles['organization_id'], $module->module_key, $now);

            return true;
        } catch (InvalidRoleClaim $e) {
            Log::error('ident.claims.v2_invalid', ['module' => $module->module_key, 'organization_id' => $roles['organization_id']]);

            return false;
        }
    }

    /**
     * Rahmen eines Tokens für die Gegenprüfung mit dem Baustein des Core.
     *
     * @return array<string, mixed>
     */
    private static function token(Account $account, ConnectedModule $module, DateTimeImmutable $now): array
    {
        return ['iss' => 'https://ident.invalid', 'sub' => (string) ($account->subject ?? $account->id), 'aud' => $module->module_key,
            'iat' => $now->getTimestamp(), 'exp' => $now->getTimestamp() + RoleClaim::MAX_LIFETIME];
    }
}
