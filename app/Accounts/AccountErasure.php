<?php

namespace App\Accounts;

use App\Models\Account;
use App\Models\Membership;
use EduKSX\Core\Data\DataChanges;
use Illuminate\Support\Facades\DB;

/**
 * Konto endgültig löschen (DB-Standard B3), gemeinsam für `user.removed` und nie verknüpfte Konten (#81). Innerhalb
 * der Transaktion des Aufrufers:
 *
 * 1. Eintrag im Löschregister (ohne Register keine Löschung),
 * 2. Historie: Bezug als Handelnde entfernen (B2) und die Einträge zu den Zugehörigkeiten des Kontos löschen, denn sie
 *    tragen Konto, Organisation und Status (B3 «überall löschen»),
 * 3. Konto löschen; Zugehörigkeiten und Modulrollen folgen über die Fremdschlüssel.
 */
final class AccountErasure
{
    public function __construct(private readonly DeletionRegister $register) {}

    public function erase(Account $account, string $reason): void
    {
        $id = (string) $account->id;
        $this->register->account($id, $reason);
        DataChanges::forget($id);
        $memberships = Membership::query()->where('account_id', $id)->pluck('id')->all();
        foreach (array_chunk($memberships, 500) as $chunk) {
            DB::table(DataChanges::table())->where('subject_type', 'memberships')->whereIn('subject_id', $chunk)->delete();
        }
        Account::query()->whereKey($id)->delete();
    }
}
