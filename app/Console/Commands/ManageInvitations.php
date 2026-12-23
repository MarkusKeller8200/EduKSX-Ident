<?php

namespace App\Console\Commands;

use App\Accounts\RegisterGuard;
use App\Portal\PortalInvitations;
use Illuminate\Console\Command;

/** Einladungen aus dem Portal (#152, EL9): abgelaufene verfallen lassen, beendete nach der Frist löschen, ohne Angaben zu Personen. */
class ManageInvitations extends Command
{
    protected $signature = 'ident:invitation {action : maintain}';

    protected $description = 'Einladungen: abgelaufene verfallen lassen und beendete löschen';

    public function handle(PortalInvitations $invitations): int
    {
        if (! app(RegisterGuard::class)->applied()) {
            $this->error('Löschregister nicht angewendet: zuerst php artisan ident:deletion-register status/apply (BETRIEB.md §10).');

            return self::FAILURE;
        }
        if ($this->argument('action') !== 'maintain') {
            $this->error('Unbekannte Aktion «'.$this->argument('action').'».');

            return self::FAILURE;
        }
        $result = $invitations->maintain();
        $this->info("Einladungen: {$result['expired']} verfallen, {$result['deleted']} gelöscht.");

        return self::SUCCESS;
    }
}
