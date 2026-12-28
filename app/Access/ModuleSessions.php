<?php

namespace App\Access;

use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Nachweis der Sitzung für die Abfrage der Personen (#183; Architektur KONZEPT-ROLLEN §8m VM22 k): Ident antwortet nur,
 * wenn es der genannten Person für dieses Modul und diese Schule in den letzten {@see MINUTES} Minuten selbst Angaben für
 * ein Zugriffstoken geliefert hat. Das Modul reicht dafür kein Token weiter.
 *
 * Festgehalten wird nur der letzte Zeitpunkt, nur für Personen, die in diesem Modul vergeben dürfen, ohne Auswertung.
 * Gelöscht wird er mit dem nächsten Lauf nach Ablauf ({@see ModuleRoleUpkeep::maintain()}, alle 5 Minuten).
 */
final class ModuleSessions
{
    public const MINUTES = 15;

    private const TABLE = 'module_role_sessions';

    public function __construct(private readonly ModulePeople $people) {}

    /** Nach einer Lieferung von Rollen für ein Zugriffstoken. Ein Fehler hier verhindert nie eine Anmeldung: Ohne Eintrag bleibt nur die Abfrage geschlossen. */
    public function delivered(Account $account, ConnectedModule $module, string $organizationId): void
    {
        try {
            if (! AssignableRoles::enabled() || ! $this->grants($account, $module, $organizationId)) {
                return;
            }
            DB::table(self::TABLE)->upsert([['account_id' => $account->id, 'module_id' => $module->id, 'organization_id' => strtolower($organizationId), 'delivered_at' => Carbon::now()]],
                ['account_id', 'module_id', 'organization_id'], ['delivered_at']);
        } catch (Throwable $e) {
            Log::error('ident.module_roles.session_failed', ['exception' => $e::class]);   // ohne Angabe zum Konto
        }
    }

    public function recent(string $accountId, ModuleScope $scope): bool
    {
        return DB::table(self::TABLE)->where(['account_id' => $accountId, 'module_id' => $scope->module->id, 'organization_id' => strtolower($scope->organization->id)])
            ->where('delivered_at', '>', self::limit())->exists();
    }

    public static function prune(): int
    {
        return DB::table(self::TABLE)->where('delivered_at', '<=', self::limit())->delete();
    }

    private function grants(Account $account, ConnectedModule $module, string $organizationId): bool
    {
        $organization = Organization::query()->find(strtolower($organizationId));
        $scope = $organization === null ? null : $this->people->scope($module, $organization);

        return $scope !== null && $scope->assignable() !== [] && $this->people->load($scope, [$account->id])[strtolower($account->id)]->granting($scope) !== null;
    }

    private static function limit(): Carbon
    {
        return Carbon::now()->subMinutes(self::MINUTES);
    }
}
