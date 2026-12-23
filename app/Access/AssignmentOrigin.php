<?php

namespace App\Access;

use App\Models\ConnectedModule;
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
        $id = AssignmentTokenIds::resolve($assignmentId, $module->module_key);   // Kennung aus dem Token (#183)
        $assignment = $id === null ? null : RoleAssignment::query()->with('account')->whereKey($id)->where('organization_id', $organizationId)
            ->whereIn('state', [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED, RoleAssignment::REVOKED])->first();
        $subject = $assignment?->account->subject;
        $now = Carbon::now();
        if ($current === null || $assignment === null || $subject === null || $subject === '' || $assignment->valid_from > $now) {
            return null;
        }
        $paused = RoleSuspension::query()->where(['organization_id' => $organizationId, 'module_id' => $module->id, 'account_id' => $assignment->account_id])
            ->where('state', RoleSuspension::ACTIVE)->where('until', '>', $now)->pluck('role')->all();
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
                    || DB::table('account_locks')->where('account_id', $assignment->account_id)->exists() => 'locked',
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
        if (Schemas::errors('access-assignment', $origin, 'v2') !== []) {
            Log::error('ident.access_assignment.invalid', ['module' => $module->module_key]);   // lieber keine als eine falsche Herkunft

            return null;
        }

        return $origin;
    }

    private static function utc(DateTimeInterface $time): string
    {
        return Carbon::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
