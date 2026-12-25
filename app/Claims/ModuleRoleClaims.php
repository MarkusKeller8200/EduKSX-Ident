<?php

namespace App\Claims;

use App\Access\AssignableRoles;
use App\Access\AssignmentReview;
use App\Access\AssignmentTokenIds;
use App\Access\ModuleRoles;
use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\ModuleAssignment;
use App\Models\RoleSuspension;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Modulzuweisungen und Aussetzungen im Token (#183; Architektur KONZEPT-ROLLEN §8m VM10, VM20, VM21):
 *
 * - Eine ausgesetzte Rolle fällt aus allen Einträgen, gleich woher sie stammt. Das gilt immer, auch wenn die Vergabe im
 *   Modul abgeschaltet ist oder das Modul den Schlüssel im Manifest nicht (mehr) führt.
 * - Die neuen Angaben (`origin`, `suspended`) stehen nur in Tokens für Module, deren freigegebenes Manifest den Schlüssel
 *   führt: Ein älterer Core wiese das ganze Token ab. `suspended` steht dort auch bei abgeschalteter Vergabe, sonst
 *   könnte sich eine Person mit lauter ausgesetzten Rollen nicht mehr anmelden (VM11).
 * - Eine Modulzuweisung zählt nur, solange die Schule die Rolle freigibt, unabhängig vom letzten Abgleich.
 */
final class ModuleRoleClaims
{
    /** Höchstzahl der Einträge in `suspended` (Schema). */
    public const MAX_SUSPENDED = 50;

    /**
     * @param  array<string, mixed>  $manifest  vom Betrieb freigegebene Fassung
     * @param  list<string>  $released  von der Schule freigegebene Rollen ({@see AssignableRoles::released()})
     * @param  list<array<string, mixed>>  $entries  Einträge aus den Funktionsrollen
     * @return array{entries: list<array<string, mixed>>, suspended: list<array{role: string, since: string, until: string}>}
     */
    public function apply(Account $account, ConnectedModule $module, string $organizationId, array $manifest, array $released, array $entries, DateTimeImmutable $now, bool $withStart): array
    {
        $key = ['organization_id' => strtolower($organizationId), 'module_id' => $module->id, 'account_id' => $account->id];
        $suspensions = RoleSuspension::query()->where($key)->where('state', RoleSuspension::ACTIVE)->where('until', '>', $now)->orderBy('role')->get()->keyBy('role');
        $held = array_fill_keys(array_map(fn (array $entry): string => (string) $entry['role'], $entries), true);
        $entries = array_values(array_filter($entries, fn (array $entry): bool => ! $suspensions->has((string) $entry['role'])));
        $ids = AssignmentTokenIds::map(array_values(array_unique(array_map(fn (array $entry): string => (string) $entry['assignment'], $entries))), $module->module_key);
        $entries = array_map(fn (array $entry): array => [...$entry, 'assignment' => $ids[strtolower((string) $entry['assignment'])]], $entries);
        if (AssignableRoles::marked($manifest) === null) {
            return ['entries' => $entries, 'suspended' => []];
        }
        $own = $released === [] || ! AssignableRoles::enabled() ? [] : ModuleAssignment::query()->where($key)->where('state', ModuleAssignment::ACTIVE)->whereIn('role', $released)
            ->where('valid_from', '<=', $now)->where('valid_until', '>', $now)->orderBy('role')->get();
        foreach ($own as $assignment) {
            $held[$assignment->role] = true;
            if ($suspensions->has($assignment->role)) {
                continue;
            }
            $entries[] = ['role' => $assignment->role, 'scopes' => ['organization' => strtolower($organizationId)], 'inherited' => false,
                'assignment' => strtolower($assignment->token_id), 'origin' => 'module',
                ...($withStart ? [AssignmentStart::KEY => self::start($assignment, $now)] : []),
                'valid_until' => $assignment->valid_until->copy()->utc()->format('Y-m-d\TH:i:s\Z')];
        }
        $suspended = [];
        // nur, was die Person sonst hätte: Eine Aussetzung allein ist keine Zuweisung (OA4)
        foreach ($suspensions->filter(fn (RoleSuspension $row): bool => isset($held[$row->role]))->take(self::MAX_SUSPENDED) as $row) {
            $suspended[] = ['role' => $row->role, 'since' => ($row->since ?? $row->until)->copy()->setTimezone(AssignmentReview::ZONE)->format('Y-m-d'), 'until' => ModuleRoles::day($row->until)];
        }

        return ['entries' => $entries, 'suspended' => $suspended];
    }

    /**
     * Einträge in der Form, die der eingebundene Core liest, für die Gegenprüfung: Er kennt `origin` noch nicht und
     * verlangt eine Quellrolle. Die Form der neuen Felder prüfen die Tests gegen das Schema der Architektur.
     *
     * @param  array<string, list<array<string, mixed>>>  $modules
     * @return array<string, list<array<string, mixed>>>
     */
    public static function readable(array $modules): array
    {
        return array_map(fn (array $entries): array => array_map(fn (array $entry): array => ($entry['origin'] ?? null) === 'module'
            ? [...array_diff_key($entry, ['origin' => true]), 'source_role' => 'org_admin'] : $entry, $entries), $modules);
    }

    /** Beginn der ununterbrochenen Geltung, höchstens 30 Tage zurück (MX22). */
    private static function start(ModuleAssignment $assignment, DateTimeImmutable $now): string
    {
        $limit = CarbonImmutable::instance($now)->utc()->subDays(AssignmentStart::MAX_DAYS);
        $from = CarbonImmutable::instance($assignment->valid_from ?? $now)->utc();

        return max($from, $limit)->format('Y-m-d');
    }
}
