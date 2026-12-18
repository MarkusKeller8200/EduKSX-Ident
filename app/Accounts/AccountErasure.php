<?php

namespace App\Accounts;

use App\Access\AccountAccess;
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
 * 3. Sperrstand (#36, E57): Entzug des Kontos (`sub`) an jedes Modul, in dem es wirksame oder gesperrte Zuweisungen
 *    hatte; der Eintrag fällt nach Ablauf aller Tokens aus dem Verlauf (Auflage A2, A11),
 * 4. Konto löschen; Zugehörigkeiten, Modulrollen und Zuweisungen folgen über die Fremdschlüssel, Bezüge als
 *    antragstellendes oder genehmigendes Konto werden geleert (Auflage A2).
 */
final class AccountErasure
{
    public function __construct(private readonly DeletionRegister $register, private readonly AccountAccess $access) {}

    /** @param  bool  $register  false nur beim Anwenden des Registers (#84): Der Eintrag steht dann schon drin. */
    public function erase(Account $account, string $reason, bool $register = true): void
    {
        $id = (string) $account->id;
        if ($register) {
            $this->register->account($id, $reason);
        }
        DataChanges::forget($id);
        $memberships = Membership::query()->where('account_id', $id)->pluck('id')->all();
        foreach (array_chunk($memberships, 500) as $chunk) {
            DB::table(DataChanges::table())->where('subject_type', 'memberships')->whereIn('subject_id', $chunk)->delete();
        }
        $this->access->changed($account, 'revoked');
        Account::query()->whereKey($id)->delete();
    }
}
