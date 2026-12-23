<?php

namespace App\Access;

use App\Models\RoleAssignment;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Meldeaufträge an die Schule (#95; KONZEPT-ROLLEN HI5, HI12, EA1; Kachel K1 Variante V1). Ident hat weder Namen noch
 * Adressen und versendet nichts: Es hält fest, **dass** der Betrieb schriftlich melden muss, an das Schulpräsidium und
 * die übrigen Berechtigten (als Funktionen, Auflage C7). Der Betrieb erledigt den Auftrag mit einer Versandreferenz
 * (C8); offene Aufträge und eine fehlende Mindestbesetzung nennt der Morgenbericht.
 *
 * Arten: `granted` und `withdrawn` (Vergabe bzw. Sperre oder Entzug einer Rolle mit Halt- oder Einschränkungsrecht oder
 * des Schulpräsidiums), `min_staffing` (weniger als zwei Konten mit dem Recht für den Halt; nur die Anzahl 0 oder 1,
 * wiederholt alle 30 Tage, solange sie besteht), `review_due` (offene Bestätigungen zum Schuljahreswechsel, nur die
 * Anzahl), `review_overdue` und `review_escalated` (letzter Organisations-Admin bzw. letzte genehmigende Stelle nicht
 * bestätigt, E48; siehe {@see AssignmentReview}). Erledigte Aufträge verschwinden nach 30 Tagen (C9).
 */
final class AccessNotices
{
    public const KINDS = ['granted', 'withdrawn', 'min_staffing', 'review_due', 'review_overdue', 'review_escalated', 'module_roles', 'module_roles_limit'];

    public const REPEAT_DAYS = 30;

    public const RETENTION_DAYS = 30;

    public const DONE_ACTION = 'ident.access_notice_done';

    /** Auftrag zu einer Zuweisung; innerhalb der Transaktion der Änderung. */
    public function forAssignment(RoleAssignment $assignment, string $kind): void
    {
        DB::table('access_notices')->insert(['id' => (string) Str::uuid7(), 'organization_id' => strtolower((string) $assignment->organization_id),
            'kind' => $kind, 'assignment_id' => strtolower((string) $assignment->id), 'function_role' => $assignment->function_role,
            'created_at' => Carbon::now()]);
    }

    /**
     * Mindestbesetzung prüfen (HI5): Organisationen mit einer Instanz eines Moduls und weniger als zwei Konten mit dem
     * Recht für den Halt erhalten einen Auftrag, höchstens alle 30 Tage. Gibt die Anzahl neuer Aufträge zurück.
     */
    public function checkMinimumStaffing(Staffing $staffing): int
    {
        $created = 0;
        $organizations = DB::table('module_instance_organizations')->distinct()->pluck('organization_id');
        foreach ($organizations as $organizationId) {
            $organizationId = strtolower((string) $organizationId);
            $count = $staffing->holdCount($organizationId);
            if ($count >= 2) {
                continue;
            }
            $recent = DB::table('access_notices')->where('organization_id', $organizationId)->where('kind', 'min_staffing')
                ->where('created_at', '>=', Carbon::now()->subDays(self::REPEAT_DAYS))->exists();
            if (! $recent) {
                DB::table('access_notices')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId,
                    'kind' => 'min_staffing', 'holders' => $count, 'created_at' => Carbon::now()]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Offene Aufträge, ältester zuerst.
     *
     * @return list<object{id: string, organization_id: string, kind: string, assignment_id: string|null, function_role: string|null, holders: int|null, reviews_open: int|null, created_at: string}>
     */
    public function open(?string $organizationId = null): array
    {
        $query = DB::table('access_notices')->whereNull('done_at')->orderBy('created_at')
            ->select(['id', 'organization_id', 'kind', 'assignment_id', 'function_role', 'holders', 'reviews_open', 'created_at']);
        if ($organizationId !== null) {
            $query->where('organization_id', strtolower($organizationId));
        }

        /** @var list<object{id: string, organization_id: string, kind: string, assignment_id: string|null, function_role: string|null, holders: int|null, reviews_open: int|null, created_at: string}> */
        return $query->get()->all();
    }

    /**
     * Abgelaufene Zuweisungen mit Halt- oder Einschränkungsrecht oder Schulpräsidium (Ende `valid_until` in den letzten
     * 30 Tagen) ergeben einmal einen Auftrag `withdrawn` (#95, HI12). Gibt die Anzahl neuer Aufträge zurück.
     */
    public function checkExpired(RoleAssignments $assignments): int
    {
        $now = Carbon::now();
        $expired = RoleAssignment::query()->where('state', RoleAssignment::ACTIVE)->whereNotNull('valid_until')
            ->where('valid_until', '<=', $now)->where('valid_until', '>=', $now->copy()->subDays(self::REPEAT_DAYS))
            ->whereNotIn('id', DB::table('access_notices')->where('kind', 'withdrawn')->whereNotNull('assignment_id')->select('assignment_id'))
            ->get();
        $created = 0;
        foreach ($expired as $assignment) {
            if ($assignments->notifiable($assignment->function_role, (string) $assignment->organization_id)) {
                $this->forAssignment($assignment, 'withdrawn');
                $created++;
            }
        }

        return $created;
    }

    /** Erinnerung an offene Bestätigungen (E28): je Organisation höchstens ein Auftrag in 30 Tagen, nur mit der Anzahl. */
    public function reviewsDue(string $organizationId, int $count): bool
    {
        $recent = DB::table('access_notices')->where('organization_id', $organizationId)->where('kind', 'review_due')
            ->where('created_at', '>', Carbon::now()->subDays(self::REPEAT_DAYS))->exists();
        if ($recent) {
            return false;
        }

        return DB::table('access_notices')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId,
            'kind' => 'review_due', 'reviews_open' => $count, 'created_at' => Carbon::now()]);
    }

    /**
     * Schritte aus einem Modul zu sichten (#183, VM13): je Organisation höchstens ein offener Auftrag. Die Anzahl zeigt
     * `ident:module-role`; Namen stehen nie darin.
     */
    public function moduleRolesOpen(string $organizationId): void
    {
        $this->once($organizationId, 'module_roles');
    }

    /** Höchstzahl der Aussetzungen eines Tages erreicht (VM10), ohne Angabe der Person. */
    public function moduleRoleLimit(string $organizationId): void
    {
        $this->once($organizationId, 'module_roles_limit');
    }

    private function once(string $organizationId, string $kind): void
    {
        $organizationId = strtolower($organizationId);
        if (DB::table('access_notices')->where('organization_id', $organizationId)->where('kind', $kind)->whereNull('done_at')->doesntExist()) {
            DB::table('access_notices')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'kind' => $kind, 'created_at' => Carbon::now()]);
        }
    }

    /** Auftrag erledigt: nur mit Versandreferenz und Kürzel, Eintrag im Sicherheitsprotokoll (C8). */
    public function done(string $id, string $dispatchReference, string $operator): bool
    {
        return DB::transaction(function () use ($id, $dispatchReference, $operator) {
            $notice = DB::table('access_notices')->where('id', strtolower($id))->whereNull('done_at')->lockForUpdate()->first();
            if ($notice === null) {
                return false;
            }
            DB::table('access_notices')->where('id', $notice->id)->update(['done_at' => Carbon::now(),
                'dispatch_reference' => $dispatchReference, 'done_by' => $operator]);
            SecurityLog::step(self::DONE_ACTION, ['type' => 'access_notice', 'id' => (string) $notice->id], 'ok', (string) $notice->organization_id,
                ['kind' => $notice->kind, 'dispatch_reference' => $dispatchReference], "Betreiber {$operator}", new Actor('operator'));

            return true;
        });
    }

    /** Erledigte Aufträge nach 30 Tagen löschen (C9). */
    public function prune(): int
    {
        return DB::table('access_notices')->whereNotNull('done_at')->where('done_at', '<', Carbon::now()->subDays(self::RETENTION_DAYS))->delete();
    }
}
