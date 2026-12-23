<?php

namespace App\Instances;

use App\Models\Account;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Facades\DB;

/** Konto, das einen Schritt des Betriebs beantragt oder bestätigt: mit der Anmeldung verknüpft und nicht gesperrt. */
final class ActingAccount
{
    /** Innerhalb der Transaktion des Schritts; hält das Konto bis zu deren Ende fest. */
    public static function assert(Account $by, string $code): void
    {
        $account = Account::query()->sharedLock()->find($by->id);
        if ($account === null || $account->subject === null || $account->subject === '' || DB::table('account_locks')->where('account_id', $account->id)->exists()) {
            throw new ProblemException(422, $code, 'Das handelnde Konto muss mit der Anmeldung verknüpft und darf nicht gesperrt sein.');
        }
    }
}
