<?php

namespace App\Access;

use App\Models\ConnectedModule;
use App\Models\ModuleAssignment;
use App\Models\RoleAssignment;
use App\Models\RoleSuspension;
use DateTimeInterface;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Vollständige Herkunft der Modulrollen einer Zuweisung für genau ein Modul (#36 T5, E53, R27; `spec/v2/access-assignment`):
 * dieselbe Struktur und dieselbe Auflösung wie im lokalen Betrieb (R44). null, wenn es die Zuweisung in der Organisation
 * nicht gibt, sie nie wirksam war (Antrag, Ablehnung, Beginn in der Zukunft), das Konto keine Kennung hat oder das Modul
 * daraus keine Modulrolle erhält. Keine Namen, keine Grundlage, keine Auftragsreferenz (Auflage A3).
 *
 * Im Modul vergebene Rollen (#183, KONZEPT-ROLLEN §8m VM23 a) stehen mit `origin` = `module` und ohne Funktionsrolle, nur für
 * Module mit dem Schlüssel im Manifest. Eine ausgesetzte Rolle sieht aus wie eine unbekannte Zuweisung.
 */
final class AssignmentOrigin
{
    public function __construct(private readonly RoleAssignments $assignments, private readonly OrganizationAccess $access) {}

    /** @return array<string, mixed>|null */
    public function for(ConnectedModule $module, string $organizationId, string $assignmentId): ?array
    {
        // zuerst lesen: eine Sperre dazwischen ergibt höchstens eine zu alte Version, nie «wirksam» mit der neuen
        $version = (int) DB::table('access_versions')->where('organization_id', $organizationId)
            ->where('module', $module->module_key)->value('security_version');
        $current = $this->access->snapshot($module, $organizationId);
        $own = ModuleAssignment::query()->with('account')->where(['token_id' => $assignmentId, 'organization_id' => $organizationId, 'module_id' => $module->id])
            ->whereIn('state', [ModuleAssignment::ACTIVE, ModuleAssignment::ENDED])->first();
        if ($own !== null) {
            return $current === null ? null : $this->granted($own, $module, $current, $version);
        }
        $id = AssignmentTokenIds::resolve($assignmentId, $module->module_key);   // Kennung aus dem Token (#183)
        $assignment = $id === null ? null : RoleAssignment::query()->with('account')->whereKey($id)->where('organization_id', $organizationId)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED, RoleAssignment::REVOKED])->first();
        $subject = $assignment?->account->subject;
        $now = Carbon::now();
        if ($current === null || $assignment === null || $subject === null || $subject === '' || $assignment->valid_from > $now) {
            return null;
        }
        $paused = self::paused($module, $organizationId, $assignment->account_id);
        $entries = array_values(array_filter($this->assignments->entriesOf($assignment, $current['access']), fn (array $e): bool => ! in_array($e['role'], $paused, true)));
        if ($entries === []) {
            return null;
        }
        $origin = [
            'organization_id' => $organizationId,
            'module' => $module->module_key,
            'assignment' => $assignmentId,
            'actor' => ['type' => RoleClaim::PERSON, 'subject' => $subject],
            'function_role' => $assignment->function_role,
            'scopes' => $assignment->scopes,
            'valid_from' => self::utc($assignment->valid_from),
            'state' => match (true) {
                $assignment->state === RoleAssignment::REVOKED => 'revoked',
                $assignment->state === RoleAssignment::SUSPENDED
                    || self::locked($assignment->account_id) => 'locked',
                $assignment->valid_until !== null && $assignment->valid_until <= $now => 'expired',
                default => 'active',
            },
            'configuration_version' => $current['version'],
            'security_version' => $version,
            'entries' => array_map(fn (array $e): array => ['role' => $e['role'], 'inherited' => $e['inherited'], 'source_role' => $e['source_role']], $entries),
        ];
        if ($assignment->valid_until !== null) {
            $origin['valid_until'] = self::utc($assignment->valid_until);
        }
        if ($assignment->approved_by !== null && $assignment->decided_at !== null) {
            $origin['approval'] = ['reference' => $assignmentId, 'approved_at' => self::utc($assignment->decided_at)];
        }

        return self::valid($origin, $origin, $module);
    }

    /**
     * Herkunft einer Modulzuweisung (VM23 a): nie die vergebende Person, ein Grund oder ein Antrag.
     *
     * @param  array{access: array<string, mixed>, version: string, assignable: list<string>, ...}  $current
     * @return array<string, mixed>|null
     */
    private function granted(ModuleAssignment $assignment, ConnectedModule $module, array $current, int $version): ?array
    {
        $now = Carbon::now();
        $subject = $assignment->account->subject;
        $active = $assignment->state === ModuleAssignment::ACTIVE;
        if (! AssignableRoles::shown($current['access']) || $subject === null || $subject === '' || $assignment->valid_from === null || $assignment->valid_from > $now
            || ($active && ! in_array($assignment->role, $current['assignable'], true))
            || in_array($assignment->role, self::paused($module, $assignment->organization_id, $assignment->account_id), true)) {
            return null;
        }
        $origin = [
            'organization_id' => strtolower($assignment->organization_id),
            'module' => $module->module_key,
            'assignment' => strtolower($assignment->token_id),
            'actor' => ['type' => RoleClaim::PERSON, 'subject' => $subject],
            'origin' => 'module',
            'scopes' => ['organization' => strtolower($assignment->organization_id)],
            'valid_from' => self::utc($assignment->valid_from),
            'valid_until' => self::utc($assignment->valid_until),
            'state' => match (true) {
                ! $active && $assignment->end_reason !== 'expired' => 'revoked',
                ! $active || $assignment->valid_until <= $now => 'expired',
                self::locked($assignment->account_id) => 'locked',
                default => 'active',
            },
            'configuration_version' => $current['version'],
            'security_version' => $version,
            'entries' => [['role' => $assignment->role, 'inherited' => false]],
        ];
        // der eingebundene Core kennt `origin` noch nicht: Gegenprüfung in seiner Form, die neue prüfen die Tests gegen das Schema der Architektur
        $readable = [...array_diff_key($origin, ['origin' => true]), 'function_role' => 'org_admin', 'entries' => [[...$origin['entries'][0], 'source_role' => 'org_admin']]];

        return self::valid($readable, $origin, $module);
    }

    /**
     * @param  array<string, mixed>  $checked
     * @param  array<string, mixed>  $origin
     * @return array<string, mixed>|null
     */
    private static function valid(array $checked, array $origin, ConnectedModule $module): ?array
    {
        if (Schemas::errors('access-assignment', $checked, 'v2') !== []) {
            Log::error('ident.access_assignment.invalid', ['module' => $module->module_key]);   // lieber keine als eine falsche Herkunft

            return null;
        }

        return $origin;
    }

    /** @return list<string> ausgesetzte Rollen der Person in diesem Modul */
    private static function paused(ConnectedModule $module, string $organizationId, string $accountId): array
    {
        /** @var list<string> */
        return RoleSuspension::query()->where(['organization_id' => strtolower($organizationId), 'module_id' => $module->id, 'account_id' => $accountId])
            ->where('state', RoleSuspension::ACTIVE)->where('until', '>', Carbon::now())->pluck('role')->all();
    }

    private static function locked(string $accountId): bool
    {
        return DB::table('account_locks')->where('account_id', $accountId)->exists();
    }

    private static function utc(DateTimeInterface $time): string
    {
        return Carbon::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
