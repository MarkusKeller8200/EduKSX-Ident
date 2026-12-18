<?php

namespace App\Console\Commands;

use App\Membership\Memberships;
use App\Models\Membership;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;

/** Bestätigte Zugehörigkeit entziehen (#11), Entscheid der Plattform: `php artisan ident:revoke <id>`. */
final class RevokeMembership extends Command
{
    protected $signature = 'ident:revoke {membership}';

    protected $description = 'Bestätigte Zugehörigkeit entziehen (Rollen weg, wirkt beim nächsten Token)';

    public function handle(Memberships $memberships): int
    {
        try {
            $memberships->revoke(Membership::query()->findOrFail($this->argument('membership')), null);
        } catch (ProblemException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Entzogen; wirkt beim nächsten Token.');

        return self::SUCCESS;
    }
}
