<?php

namespace App\Membership;

use App\Edulog\Attributes;
use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleRole;
use App\Models\Organization;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Zugehörigkeiten nach I7 und I14: Edulog erzeugt Vorschläge, bestätigt wird durch eine Person mit Rolle `admin` in
 * derselben Organisation (oder die Plattform); erst dann zählen Organisations- und Modulrollen.
 *
 * Historie (#13, DB-Standard A7): Änderungen an der Zugehörigkeit schreibt das Modell selbst (RecordsDataChanges),
 * die Modulrollen als ein Eintrag `module_roles` vorher/nachher an der Zugehörigkeit. Wer entschieden hat, steht als
 * `admin` mit Konto-ID bzw. `platform` (Entscheid der Plattform) in `actor_type`/`actor_id`.
 */
final class Memberships
{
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
     * Bestätigen und Modulrollen setzen. `$by` = null: Entscheid der Plattform (Super-Admin, DB-E6).
     *
     * @param  array<string, list<string>>  $moduleRoles  z. B. ['glossary' => ['reader']]
     */
    public function confirm(Membership $membership, ?Account $by, array $moduleRoles = [], ?string $orgRole = null): Membership
    {
        $this->assertMayDecide($membership, $by);

        return $this->decidedBy($by, fn () => DB::transaction(function () use ($membership, $by, $moduleRoles, $orgRole) {
            $membership->update([
                'status' => Membership::CONFIRMED,
                'org_role' => $orgRole ?? $membership->org_role,
                'decided_by' => $by?->id,
                'decided_at' => now(),
            ]);
            $this->replaceModuleRoles($membership, $moduleRoles);

            return $membership->refresh();
        }));
    }

    public function reject(Membership $membership, ?Account $by): Membership
    {
        $this->assertMayDecide($membership, $by);

        return $this->decidedBy($by, fn () => DB::transaction(function () use ($membership, $by) {
            $membership->update(['status' => Membership::REJECTED, 'decided_by' => $by?->id, 'decided_at' => now()]);
            $this->replaceModuleRoles($membership, []);

            return $membership;
        }));
    }

    /**
     * Modulrollen ersetzen und die Änderung als ein Eintrag in der Historie festhalten (nur wenn sich etwas ändert).
     *
     * @param  array<string, list<string>>  $moduleRoles
     */
    private function replaceModuleRoles(Membership $membership, array $moduleRoles): void
    {
        $before = self::roleMap(array_values($membership->moduleRoles()->get(['module', 'role'])->map(
            fn (ModuleRole $r) => [(string) $r->module, (string) $r->role])->all()));
        $pairs = [];
        foreach ($moduleRoles as $module => $roles) {
            foreach ($roles as $role) {
                $pairs[] = [strtolower((string) $module), strtolower((string) $role)];
            }
        }
        $after = self::roleMap($pairs);

        $membership->moduleRoles()->delete();
        foreach ($after as $module => $roles) {
            foreach ($roles as $role) {
                $membership->moduleRoles()->create(['module' => $module, 'role' => $role]);
            }
        }
        if ($before !== $after) {
            DataChanges::write('memberships', (string) $membership->getKey(), 'updated',
                DataClasses::filterChanges('memberships', ['module_roles' => ['old' => $before, 'new' => $after]]),
                (string) $membership->organization_id);
        }
    }

    /**
     * Sortierte Form für Vergleich und Historie, z. B. ['glossary' => ['editor', 'reader']].
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array<string, list<string>>
     */
    private static function roleMap(array $pairs): array
    {
        $map = [];
        foreach ($pairs as [$module, $role]) {
            $map[$module][] = $role;
        }
        ksort($map);
        foreach ($map as $module => $roles) {
            $roles = array_values(array_unique($roles));
            sort($roles);
            $map[$module] = $roles;
        }

        return $map;
    }

    /**
     * Wer entscheidet, steht in der Historie: Organisations-Admin mit Konto-ID oder die Plattform (Super-Admin, DB-E6).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function decidedBy(?Account $by, Closure $callback): mixed
    {
        $actor = $by === null ? new Actor('platform') : new Actor('admin', (string) $by->getKey());
        DataChanges::resolveActorUsing(fn () => $actor);
        try {
            return $callback();
        } finally {
            DataChanges::resolveActorUsing(null);
        }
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
