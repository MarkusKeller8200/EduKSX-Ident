<?php

namespace App\Console\Commands;

use App\Membership\Memberships;
use App\Models\Membership;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;

/**
 * Plattform-Entscheid über eine Zugehörigkeit (bis zum Portal, #3): `php artisan ident:confirm <id> --role=glossary:reader`.
 */
final class ConfirmMembership extends Command
{
    use ParsesModuleRoles, RequiresOperator;

    protected $signature = 'ident:confirm {membership} {--role=* : modul:rolle} {--admin : als Organisations-Admin (nur Schulen ohne Portal)} {--reject} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Zugehörigkeit bestätigen (mit Modulrollen) oder ablehnen – Entscheid der Plattform';

    public function handle(Memberships $memberships): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $m = Membership::query()->findOrFail($this->argument('membership'));
        if ($this->option('reject')) {
            $memberships->reject($m, null);
            $this->audit('membership.rejected', $m->organization_id, ['membership_id' => $m->id]);
            $this->info('Abgelehnt.');

            return self::SUCCESS;
        }
        // Mit Portal führt allein die Zuweisung (#103): sonst wäre jemand Admin, den die Schule nie bestätigt hat (E54)
        if ($this->option('admin') && $m->organization?->privacy_notice_version !== null) {
            $this->error('Diese Schule hat das Portal: ohne --admin bestätigen. Die Admin-Rolle vergibt die Schule dort selbst; hat sie keine Admin-Person, mit ident:first-admin.');

            return self::FAILURE;
        }
        $roles = $this->parseModuleRoles((array) $this->option('role'));
        if ($roles === null) {
            return self::INVALID;
        }
        try {
            $role = $this->option('admin') ? 'admin' : null;
            if ($m->organization?->privacy_notice_version !== null) {   // auch ein Vorschlag aus Edulog als Admin zählt hier nicht
                $role = $m->account !== null && $memberships->holdsOrgAdmin($m->account, $m->organization_id) ? 'admin' : 'member';
            }
            $memberships->confirm($m, null, $roles, $role);
        } catch (ProblemException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->audit('membership.confirmed', $m->organization_id, ['membership_id' => $m->id, 'roles' => $roles]);
        $this->info('Bestätigt.');

        return self::SUCCESS;
    }
}
