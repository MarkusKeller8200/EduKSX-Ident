<?php

namespace App\Membership;

use App\Edulog\Attributes;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Organization;
use App\Outbox\IdentEvents;
use App\Roles\ModuleRoleRules;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Zugehörigkeiten nach I7 und I14: Edulog erzeugt Vorschläge, bestätigt wird durch eine Person mit Rolle `admin` in
 * derselben Organisation (oder die Plattform); erst dann zählen Organisations- und Modulrollen.
 */
final class Memberships
{
    public function __construct(private readonly ModuleRoleRules $rules, private readonly IdentEvents $events) {}

    /**
     * Vorschläge aus den Edulog-Institutionen (`o`, Name oder Kürzel). Bestehende Entscheide bleiben unverändert.
     *
     * @return list<Membership>
     */
    public function proposeFromEdulog(Account $account, Attributes $attributes): array
    {
        $out = [];
        foreach ($attributes->values('o') as $institution) {
            $organization = Organization::findByInstitution($institution);
            if ($organization === null) {
                continue;   // unbekannte Institution: kein Vorschlag (Aufnahme der Schule ist ein eigener Ablauf)
            }
            $out[] = Membership::query()->firstOrCreate(
                ['account_id' => $account->id, 'organization_id' => $organization->id],
                ['status' => Membership::PROPOSED, 'source' => 'edulog',
                    'org_role' => $attributes->suggestsAdmin() ? 'admin' : 'member'],
            );
        }

        return $out;
    }

    /**
     * Bestätigen und Modulrollen setzen. `$by` = null: Entscheid der Plattform (Super-Admin, DB-E6). Rollen nur aus dem
     * Steckbrief angeschlossener Module (#12).
     *
     * @param  array<string, list<string>>  $moduleRoles  z. B. ['glossary' => ['reader']]
     */
    public function confirm(Membership $membership, ?Account $by, array $moduleRoles = [], ?string $orgRole = null): Membership
    {
        $this->assertMayDecide($membership, $by);
        $moduleRoles = $this->rules->validate($moduleRoles);

        return DB::transaction(function () use ($membership, $by, $moduleRoles, $orgRole) {
            $wasConfirmed = $membership->status === Membership::CONFIRMED;
            $before = $this->rolesOf($membership);
            $membership->update([
                'status' => Membership::CONFIRMED,
                'org_role' => $orgRole ?? $membership->org_role,
                'decided_by' => $by?->id,
                'decided_at' => now(),
            ]);
            $membership->moduleRoles()->delete();
            foreach ($moduleRoles as $module => $roles) {
                foreach ($roles as $role) {
                    $membership->moduleRoles()->create(['module' => $module, 'role' => $role]);
                }
            }
            // Ereignisse (#10): neue Zugehörigkeit, geänderte Rollen je Modul
            if (! $wasConfirmed) {
                $this->events->membership('added', $membership);
            }
            $this->events->rolesChanged($membership, $wasConfirmed ? $before : [], $moduleRoles);

            return $membership->refresh();
        });
    }

    public function reject(Membership $membership, ?Account $by): Membership
    {
        $this->assertMayDecide($membership, $by);

        return DB::transaction(function () use ($membership, $by) {
            $wasConfirmed = $membership->status === Membership::CONFIRMED;
            $before = $this->rolesOf($membership);
            $membership->update(['status' => Membership::REJECTED, 'decided_by' => $by?->id, 'decided_at' => now()]);
            $membership->moduleRoles()->delete();
            if ($wasConfirmed) {
                $this->events->membership('removed', $membership);
                $this->events->rolesChanged($membership, $before, []);
            }

            return $membership;
        });
    }

    /** @return array<string, list<string>> Modulrollen, wie sie jetzt gespeichert sind */
    private function rolesOf(Membership $membership): array
    {
        $out = [];
        foreach ($membership->moduleRoles()->get() as $role) {
            $out[(string) $role->module][] = (string) $role->role;
        }

        return $out;
    }

    private function assertMayDecide(Membership $membership, ?Account $by): void
    {
        if ($by === null) {
            return;
        }
        if ($by->id === $membership->account_id) {
            throw new ProblemException(403, 'self_confirmation', 'Die eigene Zugehörigkeit kann nicht selbst bestätigt werden.');
        }
        $isAdmin = Membership::query()->where('account_id', $by->id)->where('organization_id', $membership->organization_id)
            ->where('status', Membership::CONFIRMED)->where('org_role', 'admin')->exists();
        if (! $isAdmin) {
            throw new ProblemException(403, 'not_organization_admin', 'Nur Admins der Organisation dürfen bestätigen.');
        }
    }
}
