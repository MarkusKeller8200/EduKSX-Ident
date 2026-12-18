<?php

namespace App\Accounts;

use App\Models\Account;
use App\Models\Membership;
use App\Outbox\IdentEvents;
use EduKSX\Core\Data\DataChanges;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Konten ohne abgeschlossene Anmeldung löschen (#81, Risiko I13): Ein über Edulog vorgeschlagenes Konto erhält seine
 * Zitadel-Kennung (`subject`) erst, wenn die Anmeldung abgeschlossen ist. Bleibt sie aus, hätte das Konto keinen
 * Löschweg (die Löschung aus Zitadel trifft nur Konten mit `subject`). Solche Konten werden nach
 * `ident.accounts.unlinked_days` (Vorgabe 30, Entscheid 18.12.2026) samt Zugehörigkeiten und Modulrollen gelöscht.
 *
 * Wie bei `user.removed`: Bezug als Handelnde in der Historie entfernen, Eintrag im Löschregister. Ein Ereignis
 * `ident.user.deleted` entfällt (ohne `subject` kennt es kein Modul); wurde eine Zugehörigkeit schon bestätigt, gehen
 * `ident.membership.removed` und `ident.role.changed` an die Module.
 */
final class UnlinkedAccounts
{
    public function __construct(private readonly IdentEvents $events, private readonly DeletionRegister $register) {}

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
            $this->register->account((string) $account->id, DeletionRegister::REASON_UNLINKED);
            DataChanges::forget((string) $account->id);
            Account::query()->whereKey($account->id)->delete();

            return 1;
        });
    }
}
