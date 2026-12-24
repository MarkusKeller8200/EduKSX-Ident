<?php

namespace App\Accounts;

use App\Models\Account;
use App\Models\Membership;
use App\Models\PortalOperator;
use App\Outbox\IdentEvents;
use App\Portal\OperatorAccess;
use App\Portal\PortalOperators;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Konten ohne abgeschlossene Anmeldung löschen (#81, Risiko I13): Ein über Edulog vorgeschlagenes Konto erhält seine
 * Zitadel-Kennung (`subject`) erst, wenn die Anmeldung abgeschlossen ist. Bleibt sie aus, hätte das Konto keinen
 * Löschweg (die Löschung aus Zitadel trifft nur Konten mit `subject`). Solche Konten werden nach
 * `ident.accounts.unlinked_days` (Vorgabe 30, Entscheid 18.12.2026) samt Zugehörigkeiten und Modulrollen gelöscht.
 *
 * Wie bei `user.removed` (AccountErasure): Eintrag im Löschregister, Historie bereinigen. Auch schon bestätigte
 * Zugehörigkeiten gehen mit; meldet sich die Person später an, ist ein neuer Vorschlag zu bestätigen. Ein Ereignis
 * `ident.user.deleted` entfällt (ohne `subject` kennt es kein Modul); wurde eine Zugehörigkeit schon bestätigt, gehen
 * `ident.membership.removed` und `ident.role.changed` an die Module.
 */
final class UnlinkedAccounts
{
    public function __construct(private readonly IdentEvents $events, private readonly AccountErasure $erasure) {}

    /** @return int Anzahl gelöschter Konten */
    public function prune(): int
    {
        $days = max(1, (int) config('ident.accounts.unlinked_days', 30));
        $cutoff = Carbon::now()->subDays($days);
        $deleted = 0;
        Account::query()->whereNull('subject')->where('created_at', '<', $cutoff)->orderBy('id')
            ->chunkById(200, function ($accounts) use (&$deleted, $cutoff) {
                foreach ($accounts as $account) {
                    $deleted += $this->delete($account, $cutoff);
                }
            });

        return $deleted;
    }

    /**
     * Konten nach einem abgelehnten Vorschlag oder einer abgelehnten Annahme (#150, KONZEPT-IDENT VS7, I15), die in der
     * Frist zu keiner Organisation gekommen sind. Nie betroffen: Konten mit einer Zugehörigkeit in irgendeinem Zustand,
     * mit einer Zuweisung oder einer Plattformrolle.
     *
     * @return int Anzahl gelöschter Konten
     */
    public function pruneUnassigned(): int
    {
        $cutoff = Carbon::now()->subDays(max(1, (int) config('ident.accounts.unlinked_days', 30)));
        $deleted = 0;
        foreach (Account::query()->where('unassigned_since', '<', $cutoff)->orderBy('id')->pluck('id') as $id) {
            $deleted += DB::transaction(function () use ($id, $cutoff): int {
                $account = Account::query()->whereKey($id)->where('unassigned_since', '<', $cutoff)->lockForUpdate()->first();
                if ($account === null) {
                    return 0;
                }
                if (isset(PortalOperators::all()[strtolower((string) $id)]) || PortalOperator::query()->where('account_id', $id)->where('state', PortalOperator::REQUESTED)->where('created_at', '>=', OperatorAccess::limit())->exists()) {
                    return 0;   // Zugang zum Betreiberbereich (#188)
                }
                foreach (['memberships', 'role_assignments', 'platform_assignments'] as $table) {
                    if (DB::table($table)->where('account_id', $id)->exists()) {
                        $account->update(['unassigned_since' => null]);

                        return 0;
                    }
                }
                $this->events->user('deleted', $account);
                $this->erasure->erase($account, DeletionRegister::REASON_UNASSIGNED);

                return 1;
            });
        }

        return $deleted;
    }

    private function delete(Account $account, Carbon $cutoff): int
    {
        return DB::transaction(function () use ($account, $cutoff) {
            // erneut prüfen: Eine Anmeldung kann das Konto inzwischen verknüpft haben (zweite Instanz, #62)
            $gone = Account::query()->whereKey($account->id)->whereNull('subject')->where('created_at', '<', $cutoff)
                ->lockForUpdate()->exists();
            if (! $gone) {
                return 0;
            }
            $confirmed = $account->memberships()->where('status', Membership::CONFIRMED)->with('moduleRoles')->get();
            foreach ($confirmed as $membership) {
                $before = [];
                foreach ($membership->moduleRoles as $role) {
                    $before[$role->module][] = $role->role;
                }
                $this->events->membership('removed', $membership);
                $this->events->rolesChanged($membership, $before, []);
            }
            $this->erasure->erase($account, DeletionRegister::REASON_UNLINKED);

            return 1;
        });
    }
}
