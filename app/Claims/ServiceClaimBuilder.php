<?php

namespace App\Claims;

use App\Access\AccessRegister;
use App\Access\OrganizationAccess;
use App\Access\ServiceGrants;
use App\Access\ServiceScopes;
use App\Models\Account;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\ServiceGrant;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Claims im Zugriffstoken eines Dienstes (#132; Plattform S2, Gegenstück `Federation\AccessTokenVerifier` im Core):
 * `scope` mit den zugewiesenen Rechten und die Art `service` in `eduksx_roles` (mit Organisation) oder
 * `eduksx_platform`, ohne Rollen. `eduksx_orgs` mit der einen Organisation gehört zum Vertrag (`spec/v2/oidc-claims`). Ohne wirksamen Eintrag gar keine Claims: Der Core weist das Token dann ab.
 *
 * Was der Dienst angefordert hat, spielt keine Rolle. Die Zielgruppe wählt er bei Zitadel selbst; darum nennt sein
 * Eintrag genau ein Modul, und Scopes tragen dessen Präfix.
 */
final class ServiceClaimBuilder
{
    public function __construct(private readonly ServiceScopes $scopes, private readonly ServiceGrants $grants, private readonly OrganizationAccess $access, private readonly AccessRegister $register) {}

    /** @return array<string, mixed> Claim → Wert */
    public function build(string $issuer, string $subject): array
    {
        $grant = ServiceGrant::query()->with('module')->where('issuer', $issuer)->where('subject', $subject)
            ->orderByRaw("case when state in ('active', 'suspended') then 0 else 1 end")->orderByDesc('created_at')->first();
        if ($grant === null) {
            return [];
        }
        $module = $grant->module;
        $platform = $grant->organization_id === null;
        $scopes = $this->scopes->allowed($module, $grant->scopes, $platform);
        $reason = match (true) {
            $grant->state !== RoleAssignment::ACTIVE => $grant->state,   // auch ein entzogenes, weiter benutztes Dienstkonto fällt auf
            $grant->valid_until <= Carbon::now() => 'expired',
            ! $module->active => 'module_inactive',
            ! $this->scopes->reaches($module, $grant->organization_id) => 'not_assigned',
            $scopes === [] => 'no_scope',
            // ein geändertes Manifest darf hinter einem bestätigten Scope nicht mehr freigeben, als bestätigt wurde
            $grant->release_reference === null && $this->scopes->needsRelease($module, $scopes, $platform) => 'release_missing',
            $grant->valid_until > ServiceGrants::latestEnd($grant, $this->scopes->privileged($module, $scopes, $platform)) => 'too_long',
            Account::query()->where('issuer', $issuer)->where('subject', $subject)->exists() => 'person',
            // auch hier geprüft, falls der tägliche Lauf ausfällt (MX15)
            $this->grants->review($grant, 'system') => 'responsible_missing',
            default => null,
        };
        if ($reason !== null) {
            $this->denied($grant, $reason);

            return [];
        }
        $this->issued($grant);
        // leeres Objekt statt Liste: keine Rollen, nur Scopes
        $claim = ['actor' => RoleClaim::SERVICE, 'modules' => (object) []];
        if ($platform) {
            return ['scope' => implode(' ', $scopes), 'eduksx_platform' => ['version' => $this->register->current($module)->fingerprint ?? 'none', ...$claim]];
        }
        $id = strtolower((string) $grant->organization_id);

        return [
            'scope' => implode(' ', $scopes),
            'eduksx_orgs' => [['id' => $id, 'name' => (string) Organization::query()->whereKey($id)->value('name')]],
            'eduksx_roles' => ['organization_id' => $id, 'version' => $this->access->version($module, $id) ?? 'none', ...$claim],
        ];
    }

    /** Letzte Ausstellung nur als Datum (API C1), höchstens einmal je Tag geschrieben. */
    private function issued(ServiceGrant $grant): void
    {
        $today = Carbon::now()->toDateString();
        if ($grant->last_issued_on === null || substr($grant->last_issued_on, 0, 10) !== $today) {
            ServiceGrant::query()->whereKey($grant->id)->toBase()->update(['last_issued_on' => $today]);
        }
    }

    /** Abgewiesene Ausstellung ins Sicherheitsprotokoll, gleiche höchstens einmal je Stunde. */
    private function denied(ServiceGrant $grant, string $reason): void
    {
        if (Cache::add("ident.service_grant.denied.{$grant->id}.{$reason}", 1, 3600)) {
            SecurityLog::record('ident.service_token.denied', $grant->organization_id, ['grant_id' => $grant->id, 'reason' => $reason, 'result' => 'denied'], 'Brücke', Actor::system());
        }
    }
}
