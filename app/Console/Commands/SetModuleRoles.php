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
    use ParsesModuleRoles;

    protected $signature = 'ident:roles {membership} {--set=* : modul:rolle (ersetzt alle bisherigen)} {--clear : alle Modulrollen entfernen}';

    protected $description = 'Modulrollen einer bestätigten Zugehörigkeit ersetzen (wirkt beim nächsten Token)';

    public function handle(Memberships $memberships): int
    {
        $specs = (array) $this->option('set');
        if ($specs === [] && ! $this->option('clear')) {
            $this->error('--set=modul:rolle oder --clear angeben.');

            return self::INVALID;
        }
        $roles = $this->parseModuleRoles($specs);
        if ($roles === null) {
            return self::INVALID;
        }
        try {
            $memberships->setRoles(Membership::query()->findOrFail($this->argument('membership')), null, $roles);
        } catch (ProblemException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Rollen gesetzt; wirkt beim nächsten Token.');

        return self::SUCCESS;
    }
}
