<?php

namespace App\Console\Commands;

use App\Membership\Memberships;
use App\Models\Membership;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;

/**
 * Modulrollen einer bestätigten Zugehörigkeit ersetzen (#11), Entscheid der Plattform:
 * `php artisan ident:roles <id> --set=glossary:editor --set=codex:reader` bzw. `--clear` (alle entfernen).
 */
final class SetModuleRoles extends Command
{
    use ParsesModuleRoles, RequiresOperator;

    protected $signature = 'ident:roles {membership} {--set=* : modul:rolle (ersetzt alle bisherigen)} {--clear : alle Modulrollen entfernen} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Modulrollen einer bestätigten Zugehörigkeit ersetzen (wirkt beim nächsten Token)';

    public function handle(Memberships $memberships): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $specs = (array) $this->option('set');
        if ($specs === [] && ! $this->option('clear')) {
            $this->error('--set=modul:rolle oder --clear angeben.');

            return self::INVALID;
        }
        $roles = $this->parseModuleRoles($specs);
        if ($roles === null) {
            return self::INVALID;
        }
        $m = Membership::query()->findOrFail($this->argument('membership'));
        try {
            $memberships->setRoles($m, null, $roles);
        } catch (ProblemException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->audit('membership.roles_changed', $m->organization_id, ['membership_id' => $m->id, 'roles' => $roles]);
        $this->info('Rollen gesetzt; wirkt beim nächsten Token.');

        return self::SUCCESS;
    }
}
