<?php

namespace App\Console\Commands;

use App\Accounts\RegisterGuard;
use App\Accounts\UnlinkedAccounts;
use App\Models\Account;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Konten pflegen (#81):
 *
 *     php artisan ident:accounts prune-unlinked   (täglich geplant: nie verknüpfte Konten nach der Frist löschen)
 *     php artisan ident:accounts add --subject=<Benutzer-ID in Zitadel>   (Konto einer Betreiberperson, #188)
 */
final class ManageAccounts extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:accounts {action : prune-unlinked, add} {--subject= : Benutzer-ID beim Anbieter der Anmeldung (add)} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Konten ohne abgeschlossene Anmeldung nach der Frist löschen (IDENT_UNLINKED_ACCOUNT_DAYS), Konto einer Betreiberperson anlegen';

    public function handle(UnlinkedAccounts $accounts): int
    {
        if ($this->argument('action') === 'add') {
            return $this->add();
        }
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

    /** Ohne Edulog entsteht sonst nur mit einer Einladung ein Konto, und die stellt eine Betreiberperson aus. Ohne Rechte, Name und Adresse. */
    private function add(): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $subject = $this->option('subject');
        if (! is_string($subject) || preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $subject) !== 1) {
            $this->error('--subject=<Benutzer-ID in Zitadel> angeben, nie eine E-Mail-Adresse.');

            return self::INVALID;
        }
        $account = Account::query()->firstOrCreate(['issuer' => (string) config('ident.issuer'), 'subject' => $subject]);
        if ($account->wasRecentlyCreated) {
            $this->audit('account.added', null, ['account_id' => $account->id]);
        }
        $this->line(($account->wasRecentlyCreated ? 'Konto angelegt: ' : 'Konto gibt es schon: ').$account->id);

        return self::SUCCESS;
    }
}
