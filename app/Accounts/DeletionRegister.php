<?php

namespace App\Accounts;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Löschregister von Ident (DB-Standard B3): Jede endgültige Löschung eines Kontos wird ausserhalb der Datenbank
 * angehängt, damit eine zurückgespielte Sicherung gelöschte Personen nicht wiederbelebt. Eine Zeile JSON je Löschung
 * mit Art, Konto-UUID, Zeitpunkt und Grund – keine Personendaten (kein Name, keine E-Mail, kein `subject`).
 *
 * Ablage nur anhängend unter `ident.deletion_register` (Betrieb: `/opt/eduksx/loeschregister/ident/`, ausserhalb
 * `data/`, KONZEPT-SELBSTHOSTING 4.3a). Gelingt das Schreiben nicht, wirft die Methode: Die Löschung wird dann mit der
 * Transaktion zurückgerollt und beim nächsten Lauf wiederholt. Der Eintrag entsteht vor dem Commit: Scheitert dieser,
 * steht ein noch lebendes Konto im Register (lieber verwerfen als wiederbeleben); wer das Register anwendet, prüft vor
 * dem Löschen den Grund und ob das Konto inzwischen verknüpft ist.
 *
 * In Produktion muss `IDENT_DELETION_REGISTER` gesetzt sein; der Ersatz unter `storage/` läge in der Sicherung der
 * Anwendung (B3 Nr. 2). Die Datei hat die Rechte 0600.
 */
final class DeletionRegister
{
    public const REASON_UNLINKED = 'unlinked_expired';

    public const REASON_ZITADEL_REMOVED = 'zitadel_user_removed';

    public function account(string $accountId, string $reason): void
    {
        $path = config('ident.deletion_register');
        if (! is_string($path) || $path === '') {
            if (app()->isProduction()) {
                throw new RuntimeException('Löschregister nicht eingerichtet: IDENT_DELETION_REGISTER setzen.');
            }
            $path = storage_path('app/loeschregister/register.jsonl');
        }
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Löschregister nicht beschreibbar.');
        }
        $line = json_encode(['kind' => 'account', 'id' => $accountId, 'at' => Carbon::now()->toIso8601ZuluString(),
            'reason' => $reason], JSON_THROW_ON_ERROR)."\n";
        $new = ! is_file($path);
        if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Löschregister nicht beschreibbar.');
        }
        if ($new) {
            @chmod($path, 0600);
        }
    }
}
