<?php

namespace App\Claims;

use App\Access\AccessRegister;
use App\Access\OrganizationAccess;
use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Access\TransitionGuests;
use App\Access\Transitions;
use App\Models\Account;
use App\Models\ClientBinding;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\ModuleAccessManifest;
use App\Models\RoleAssignment;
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
 * - `eduksx_orgs` nennt nur die Organisation des Tokens, ohne `role` (OA7, A8); leer, wo es keine trägt,
 * - kein Token statt eines Tokens ohne Rollen (#162, KONZEPT-ANMELDUNG §4b OA4): {@see bound()} für eine fest
 *   zugeordnete Anwendung, sonst wenn die Organisation nicht bestimmbar ist.
 *
 * Vor der Ausgabe liest der Baustein des Core den Claim wie ein Modul (`RoleClaim::read`); besteht er das nicht,
 * gibt Ident keine Rollen aus.
 */
final class RoleClaimBuilder
{
    public function __construct(private readonly AccessRegister $register, private readonly OrganizationAccess $access, private readonly RoleAssignments $assignments,
        private readonly PlatformAssignments $platform, private readonly TransitionGuests $guests, private readonly ModuleRoleClaims $moduleRoles) {}

    /** Gilt für das Modul der Claim Version 2? */
    public function manifestFor(ConnectedModule $module): ?ModuleAccessManifest
    {
        return $module->active ? $this->register->current($module) : null;
    }

    /**
     * Anwendung ohne feste Zuordnung. Es zählen nur Organisationen mit einem Eintrag für dieses Modul; bei mehreren ohne
     * Anforderung gibt es kein Token, bis die Person wählen kann (OA3, #146). Hat die Person nirgends einen Eintrag, gibt
     * es nur bei «nur Anmeldung» ein Token, ohne Rollen und ohne Organisation (OA4 c), nie für Lernende und
     * Erziehungsberechtigte, gleich an welcher Schule.
     *
     * @param  list<string>  $requested  angeforderte Organisationen (aus den Scopes der Anmeldung)
     * @param  bool  $loginOnly  Vermerk «nur Anmeldung» der Anwendung
     * @return array{eduksx_orgs: list<array{id: string, name: string}>, eduksx_roles?: array<string, mixed>}
     */
    public function build(Account $account, ConnectedModule $module, array $requested, DateTimeImmutable $now, bool $loginOnly = false): array
    {
        $this->assertUnlocked($account);
        $orgs = $this->organizations($account, $module);
        $claims = array_filter(array_map(fn (string $id): ?array => $this->roles($account, $module, $id, $now), array_combine(array_keys($orgs), array_keys($orgs))));
        $assigned = array_filter($claims, fn (array $roles): bool => self::assigned($roles, $module));
        if ($requested !== []) {
            $roles = count($requested) === 1 ? $assigned[$requested[0]] ?? null : null;
            if ($roles === null) {
                throw new TokenRefused(count($requested) === 1 ? 'no_assignment' : 'several');
            }
        } elseif ($assigned === [] && $loginOnly) {
            return $this->loginOnly($account);
        } else {
            $roles = count($assigned) === 1 ? array_first($assigned) : throw new TokenRefused($assigned === [] ? 'no_assignment' : 'several');
        }
        $organization = $orgs[$roles['organization_id']];
        if (! $this->selfCheck($account, $module, [$organization], $roles, $now)) {
            throw new TokenRefused('claim_invalid');
        }

        return ['eduksx_orgs' => [$organization], 'eduksx_roles' => $roles];
    }

    /**
     * Die eine Form «nur Anmeldung» (OA4 c): leeres `eduksx_orgs`, weder `eduksx_roles` noch `eduksx_platform`.
     *
     * @return array{eduksx_orgs: array{}}
     */
    public function loginOnly(?Account $account): array
    {
        if ($account === null) {
            throw new TokenRefused('unknown_account');
        }
        $this->assertUnlocked($account);
        if ($this->assignments->isPupilOrGuardian($account)) {
            throw new TokenRefused('excluded_group');
        }

        return ['eduksx_orgs' => []];
    }

    /**
     * Fest zugeordnete Anwendung (#162, OA2): nur diese Organisation, auch in `eduksx_orgs`, und nur mit mindestens einem
     * Eintrag für das Modul. Jede andere Lage endet ohne Token.
     *
     * An der Registry genügt eine Zuweisung im Übertritt ohne Zugehörigkeit (#37, KONZEPT-IDENT UT12): Das Token trägt dann nur diese
     * Rollen. {@see build()} kennt den Fall nicht, eine solche Schule steht nie zur Wahl.
     *
     * @param  list<string>  $requested
     * @return array{eduksx_orgs: list<array{id: string, name: string}>, eduksx_roles: array<string, mixed>}
     */
    public function bound(?Account $account, ClientBinding $binding, array $requested, DateTimeImmutable $now): array
    {
        $module = $binding->module;
        $id = $binding->organization_id === null ? null : strtolower($binding->organization_id);
        if ($binding->state !== ClientBinding::ACTIVE || $module === null || $id === null || $binding->instance_id === null) {
            throw new TokenRefused('binding_ended');
        }
        if ($this->manifestFor($module) === null) {
            throw new TokenRefused('module_unavailable');
        }
        if (array_diff($requested, [$id]) !== []) {
            throw new TokenRefused('other_organization');
        }
        if ($account !== null) {
            $this->assertUnlocked($account);
        }
        $organization = $account === null ? null : $this->organizations($account, $module)[$id] ?? null;
        $guest = null;
        if ($account !== null && $organization === null && $module->module_key === Transitions::MODULE) {
            $guest = $this->guests->of($id, [(string) $account->id]);
            $organization = $guest === [] ? null : $this->organizations(null, $module)[$id] ?? null;
        }
        $roles = $account === null || $organization === null ? null : $this->roles($account, $module, $id, $now, $guest);
        if ($account === null || $organization === null || $roles === null || ! self::assigned($roles, $module)) {
            throw new TokenRefused('no_assignment');
        }
        if (! $this->selfCheck($account, $module, [$organization], $roles, $now)) {
            throw new TokenRefused('claim_invalid');
        }

        return ['eduksx_orgs' => [$organization], 'eduksx_roles' => $roles];
    }

    /** Sperre des Kontos bei jeder Ausstellung und Erneuerung prüfen (OA4), nicht nur über den Sperrstand der Module. */
    private function assertUnlocked(Account $account): void
    {
        if (DB::table('account_locks')->where('account_id', $account->id)->exists()) {
            throw new TokenRefused('account_locked');
        }
    }

    /**
     * Zuweisung zum Modul (OA4)? Auch, wenn alle Rollen der Person gerade ausgesetzt sind (VM11): Sie meldet sich an und sieht das.
     *
     * @param  array<string, mixed>  $roles
     */
    private static function assigned(array $roles, ConnectedModule $module): bool
    {
        return $roles['modules'][$module->module_key] !== [] || ($roles['suspended'] ?? []) !== [];
    }

    /**
     * @param  list<RoleAssignment>|null  $only  nur diese Zuweisungen (Übertritt ohne Zugehörigkeit), dann nie eine Modulzuweisung (VM20)
     * @return ?array{organization_id: string, version: string, actor: string, modules: array<string, list<array<string, mixed>>>, suspended?: list<array{role: string, since: string, until: string}>}
     */
    private function roles(Account $account, ConnectedModule $module, string $organizationId, DateTimeImmutable $now, ?array $only = null): ?array
    {
        $current = $this->access->snapshot($module, $organizationId);

        if ($current === null) {
            return null;
        }
        $withStart = AssignmentStart::enabledFor($module);
        $entries = $this->assignments->entries($account, $organizationId, $current['access'], $now, $withStart ? $this->access->mappedSince($module, $organizationId, $now) : null, $only);
        $claim = $this->moduleRoles->apply($account, $module, $organizationId, $current['access'], $only === null ? $current['assignable'] : [], $entries, $now, $withStart);

        return [
            'organization_id' => $organizationId,
            'version' => $current['version'],
            'actor' => RoleClaim::PERSON,
            'modules' => [$module->module_key => $claim['entries']],
            ...($claim['suspended'] === [] ? [] : ['suspended' => $claim['suspended']]),
        ];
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
        $entries = $manifest === null ? [] : $this->platform->entries($account, $module, $manifest->access, AssignmentStart::enabledFor($module) ? $now : null);
        if ($manifest === null || $entries === []) {
            return null;
        }
        $claim = ['version' => $manifest->fingerprint, 'actor' => RoleClaim::PERSON, 'modules' => [$module->module_key => $entries]];
        try {
            PlatformClaim::read([...self::token($account, $module, $now), 'eduksx_platform' => [...$claim, 'modules' => AssignmentStart::without($claim['modules'])]], $module->module_key, $module->module_key, $now);
        } catch (InvalidRoleClaim) {
            Log::error('ident.claims.platform_invalid', ['module' => $module->module_key]);

            return null;
        }

        return $claim;
    }

    /**
     * Bestätigte Organisationen der Person, in denen das Modul eingetragen ist: ID → Auswahl. Ohne Konto alle Organisationen des Moduls.
     *
     * @return array<string, array{id: string, name: string}>
     */
    private function organizations(?Account $account, ConnectedModule $module): array
    {
        $rows = DB::table('organizations')
            ->join('module_instance_organizations', 'module_instance_organizations.organization_id', '=', 'organizations.id')
            ->join('module_instances', 'module_instances.id', '=', 'module_instance_organizations.instance_id')
            ->when($account !== null, fn ($q) => $q->whereIn('organizations.id', Membership::query()->where('account_id', $account?->id)
                ->where('status', Membership::CONFIRMED)->select('organization_id')))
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
     * @param  list<array{id: string, name: string}>  $orgs
     * @param  array<string, mixed>  $roles
     */
    private function selfCheck(Account $account, ConnectedModule $module, array $orgs, array $roles, DateTimeImmutable $now): bool
    {
        $claims = [...self::token($account, $module, $now), 'eduksx_orgs' => $orgs, 'eduksx_roles' => [...$roles, 'modules' => AssignmentStart::without((array) $roles['modules'])]];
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
