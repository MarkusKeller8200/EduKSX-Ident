<?php

namespace App\Accounts;

use App\Access\AccessRegister;
use App\Access\ModuleRoleUpkeep;
use App\Access\OrganizationAccess;
use App\Access\PlatformAssignments;
use App\Access\RoleAssignments;
use App\Access\TransitionGuests;
use App\Access\Transitions;
use App\Models\Account;
use App\Models\Membership;
use App\Models\ModuleInstance;
use App\Models\RoleAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Bestandsabgleich (#92, #169, KONZEPT-BESTANDSABGLEICH §4.1, BA9, BA10, BA17): Status je Eintrag für die anfragende
 * Instanz. Mit Organisation in dieser Reihenfolge:
 *
 * 1. Organisation gehört nicht zur Instanz (oder besteht nicht) → `removed`, ohne das Konto nachzuschlagen (R3),
 * 2. kein Konto zu Aussteller und Subjekt → `unknown`,
 * 3. keine bestätigte Zugehörigkeit zu dieser Organisation → `removed`,
 * 4. keine Zuweisung für das Modul der Instanz an genau dieser Zugehörigkeit → `unassigned` (R2),
 * 5. sonst `active`.
 *
 * Im Übertritt (#37, KONZEPT-IDENT UT12, BA18) ist eine gültige Zuweisung für die Registry `active`, auch ohne
 * Zugehörigkeit; nach ihrem Ende und bei gesperrtem Konto gilt Punkt 3, also `removed`. Nur bei Anfragen mit Organisation.
 *
 * Ohne Organisation zählen alle Organisationen der Instanz zusammen, dazu eine gültige Plattformrolle für das Modul;
 * die Antwort nennt nie, was zutrifft.
 *
 * Zuweisung heisst: bei einem Modul mit freigegebenem Berechtigungsmanifest eine Funktionsrolle, die dort eine
 * Modulrolle ergibt (wie im Claim Version 2), sonst eine Modulrolle an der Zugehörigkeit (Version 1). Sperren ändern den
 * Status nicht (MX13). Die Anzahl Abfragen hängt nicht von der Anzahl Einträge ab. Nichts wird gespeichert.
 */
final class AccountStatus
{
    public const ACTIVE = 'active';

    public const UNASSIGNED = 'unassigned';

    public const REMOVED = 'removed';

    public const UNKNOWN = 'unknown';

    /** Gesperrte Zuweisungen zählen mit (MX13). */
    private const ASSIGNED = [RoleAssignment::ACTIVE, RoleAssignment::SUSPENDED];

    public function __construct(private readonly AccessRegister $register, private readonly OrganizationAccess $access,
        private readonly RoleAssignments $assignments, private readonly PlatformAssignments $platform,
        private readonly TransitionGuests $guests) {}

    /**
     * @param  list<array{subject: string, organization_id?: string}>  $entries  geprüft; Organisation wird so zurückgegeben, wie gesendet
     * @return list<array{subject: string, organization_id?: string, status: string}>
     */
    public function resolve(ModuleInstance $instance, string $issuer, array $entries): array
    {
        $own = array_flip(array_map('strtolower', $instance->organizationIds()));
        $subjects = [];
        foreach ($entries as $entry) {
            if (! isset($entry['organization_id']) || isset($own[strtolower($entry['organization_id'])])) {
                $subjects[$entry['subject']] = true;
            }
        }

        $accounts = [];
        // Subjekte aus Ziffern würden als Schlüssel zu int: als Text binden
        foreach (array_chunk(array_map('strval', array_keys($subjects)), 500) as $chunk) {
            foreach (Account::query()->where('issuer', $issuer)->whereIn('subject', $chunk)->get(['id', 'subject']) as $account) {
                $accounts[(string) $account->subject] = (string) $account->id;
            }
        }
        $memberships = $accounts === [] ? [] : $this->memberships($instance, array_map('strval', array_keys($own)), array_values($accounts));
        $transitions = $accounts === [] ? [] : $this->transitions($instance, array_map('strval', array_keys($own)), array_values($accounts));
        $platform = $accounts === [] ? [] : $this->platformAccounts($instance, array_values($accounts));

        $result = [];
        foreach ($entries as $entry) {
            $account = $accounts[$entry['subject']] ?? null;
            $status = isset($entry['organization_id'])
                ? (isset($transitions[$account ?? ''][strtolower($entry['organization_id'])]) ? self::ACTIVE
                    : self::inOrganization($account, strtolower($entry['organization_id']), $own, $memberships))
                : self::inInstance($account, $memberships, $platform);
            $result[] = [...$entry, 'status' => $status];
        }

        return $result;
    }

    /** Bestand der Instanz für die Mengenbegrenzung: bestätigte Zugehörigkeiten in ihren Organisationen, an der Registry auch Konten im Übertritt. */
    public function inventory(ModuleInstance $instance): int
    {
        $members = Membership::query()->whereIn('organization_id', $instance->organizationIds())->where('status', Membership::CONFIRMED)->count();

        return $members + ($instance->module->module_key === Transitions::MODULE ? array_sum(array_map(fn (string $id): int => count(array_unique(
            array_column($this->guests->of($id, null, self::ASSIGNED), 'account_id'))), $instance->organizationIds())) : 0);
    }

    /**
     * @param  array<string, int>  $own
     * @param  array<string, array<string, bool>>  $memberships
     */
    private static function inOrganization(?string $account, string $organization, array $own, array $memberships): string
    {
        return match (true) {
            ! isset($own[$organization]) => self::REMOVED,
            $account === null => self::UNKNOWN,
            ! isset($memberships[$account][$organization]) => self::REMOVED,
            ! $memberships[$account][$organization] => self::UNASSIGNED,
            default => self::ACTIVE,
        };
    }

    /**
     * @param  array<string, array<string, bool>>  $memberships
     * @param  array<string, true>  $platform
     */
    private static function inInstance(?string $account, array $memberships, array $platform): string
    {
        return match (true) {
            $account === null => self::UNKNOWN,
            isset($platform[$account]), in_array(true, $memberships[$account] ?? [], true) => self::ACTIVE,
            isset($memberships[$account]) => self::UNASSIGNED,
            default => self::REMOVED,
        };
    }

    /**
     * Bestätigte Zugehörigkeiten: Konto → Organisation → hat dort eine Zuweisung für das Modul.
     *
     * @param  list<string>  $organizations
     * @param  list<string>  $accounts
     * @return array<string, array<string, bool>>
     */
    private function memberships(ModuleInstance $instance, array $organizations, array $accounts): array
    {
        $module = $instance->module;
        $out = [];
        $byOrganization = [];
        $rows = Membership::query()->whereIn('account_id', $accounts)->whereIn('organization_id', $organizations)->where('status', Membership::CONFIRMED)
            ->withCount(['moduleRoles' => fn ($q) => $q->where('module', $module->module_key)])->get(['id', 'account_id', 'organization_id']);
        foreach ($rows as $row) {
            $organization = strtolower((string) $row->organization_id);
            $out[(string) $row->account_id][$organization] = (int) $row->getAttribute('module_roles_count') > 0;
            $byOrganization[$organization][] = (string) $row->account_id;
        }
        if ($this->register->current($module) === null) {
            return $out;   // Claim Version 1
        }
        foreach ($byOrganization as $organization => $members) {
            $access = $this->access->for($module, (string) $organization);
            $assigned = $access === null ? [] : $this->assignments->assigned((string) $organization, $access, $members)
                + ModuleRoleUpkeep::assigned((string) $organization, $module->id, $members);   // im Modul vergeben (#183, VM2)
            foreach ($members as $account) {
                $out[$account][$organization] = isset($assigned[$account]);
            }
        }

        return $out;
    }

    /**
     * Konten ohne Zugehörigkeit mit einer gültigen Zuweisung im Übertritt (BA18): Konto → Organisation.
     *
     * @param  list<string>  $organizations
     * @param  list<string>  $accounts
     * @return array<string, array<string, true>>
     */
    private function transitions(ModuleInstance $instance, array $organizations, array $accounts): array
    {
        $out = [];
        foreach ($instance->module->module_key === Transitions::MODULE ? $organizations : [] as $organization) {
            $guests = $this->guests->of($organization, $accounts, self::ASSIGNED);
            $access = $guests === [] ? null : $this->access->for($instance->module, $organization);
            foreach ($guests as $assignment) {
                if ($access !== null && $this->assignments->entriesOf($assignment, $access) !== []) {
                    $out[$assignment->account_id][$organization] = true;
                }
            }
        }
        // anders als bei einer Zugehörigkeit (MX13): Bei gesperrtem Konto gilt die Zuweisung nicht
        $locked = $out === [] ? [] : DB::table('account_locks')->whereIn('account_id', array_keys($out))->pluck('account_id')->all();

        return array_diff_key($out, array_flip($locked));
    }

    /**
     * @param  list<string>  $accounts
     * @return array<string, true>
     */
    private function platformAccounts(ModuleInstance $instance, array $accounts): array
    {
        $manifest = $this->register->current($instance->module);

        return $manifest === null ? [] : $this->platform->assigned($instance->module, $manifest->access, $accounts);
    }
}
