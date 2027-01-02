<?php

namespace App\Console\Commands;

use App\Accounts\RegisterGuard;
use App\Membership\ListComparison;
use App\Membership\MembershipTerms;
use Illuminate\Console\Command;

/** Befristete Zugehörigkeiten beenden und alte Anträge aus einem Listenabgleich aufräumen (#260, ZK9, SL4), ohne Angaben zu Personen. */
class MaintainMemberships extends Command
{
    protected $signature = 'ident:membership-terms {--operator=planer : Kürzel der handelnden Stelle}';

    protected $description = 'Zugehörigkeiten: befristen, Abgelaufenes beenden, alte Anträge auf Entzug aufräumen';

    public function handle(MembershipTerms $terms, ListComparison $comparison): int
    {
        if (! app(RegisterGuard::class)->applied()) {
            $this->error('Löschregister nicht angewendet: zuerst php artisan ident:deletion-register status/apply (BETRIEB.md §10).');

            return self::FAILURE;
        }
        $result = $terms->run((string) $this->option('operator'));
        $old = $comparison->maintain();
        $this->info("Zugehörigkeiten: {$result['limited']} neu befristet, {$result['ended']} beendet, {$result['kept']} letzte Admin-Person gemeldet. Anträge auf Entzug: {$old['expired']} verfallen, {$old['deleted']} gelöscht.");

        return self::SUCCESS;
    }
}
