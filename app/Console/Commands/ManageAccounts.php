<?php

namespace App\Console\Commands;

use App\Accounts\RegisterGuard;
use App\Accounts\UnlinkedAccounts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Konten pflegen (#81):
 *
 *     php artisan ident:accounts prune-unlinked   (täglich geplant: nie verknüpfte Konten nach der Frist löschen)
 */
final class ManageAccounts extends Command
{
    protected $signature = 'ident:accounts {action : prune-unlinked}';

    protected $description = 'Konten ohne abgeschlossene Anmeldung nach der Frist löschen (IDENT_UNLINKED_ACCOUNT_DAYS)';

    public function handle(UnlinkedAccounts $accounts): int
    {
        // Löschregister nicht angewendet (#84, M1): erst anwenden, dann weiter löschen
        if (! app(RegisterGuard::class)->applied()) {
            $this->error('Löschregister nicht angewendet: zuerst php artisan ident:deletion-register status/apply (BETRIEB.md §10).');

            return self::FAILURE;
        }
        if ($this->argument('action') !== 'prune-unlinked') {
            $this->error('Unbekannte Aktion «'.$this->argument('action').'».');

            return self::FAILURE;
        }
        $deleted = $accounts->prune();
        Log::info('ident.accounts.pruned_unlinked', ['count' => $deleted]);
        $this->line("{$deleted} nie verknüpfte(s) Konto/Konten gelöscht.");
        $unassigned = $accounts->pruneUnassigned();
        Log::info('ident.accounts.pruned_unassigned', ['count' => $unassigned]);
        $this->line("{$unassigned} Konto/Konten ohne Zugehörigkeit gelöscht.");

        return self::SUCCESS;
    }
}
