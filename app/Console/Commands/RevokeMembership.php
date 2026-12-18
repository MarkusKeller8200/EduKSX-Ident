<?php

namespace App\Console\Commands;

use App\Membership\Memberships;
use App\Models\Membership;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;

/** Bestätigte Zugehörigkeit entziehen (#11), Entscheid der Plattform: `php artisan ident:revoke <id>`. */
final class RevokeMembership extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:revoke {membership} {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR)}';

    protected $description = 'Bestätigte Zugehörigkeit entziehen (Rollen weg, wirkt beim nächsten Token)';

    public function handle(Memberships $memberships): int
    {
        if ($this->operator() === null) {
            return self::INVALID;
        }
        $m = Membership::query()->findOrFail($this->argument('membership'));
        try {
            $memberships->revoke($m, null);
        } catch (ProblemException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->audit('membership.revoked', $m->organization_id, ['membership_id' => $m->id]);
        $this->info('Entzogen; wirkt beim nächsten Token.');

        return self::SUCCESS;
    }
}
