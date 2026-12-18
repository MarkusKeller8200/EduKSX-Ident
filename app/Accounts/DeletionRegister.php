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
 * Transaktion zurückgerollt und beim nächsten Lauf wiederholt.
 */
final class DeletionRegister
{
    public const REASON_UNLINKED = 'unlinked_expired';

    public const REASON_ZITADEL_REMOVED = 'zitadel_user_removed';

    public function account(string $accountId, string $reason): void
    {
        $path = (string) config('ident.deletion_register');
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Löschregister nicht beschreibbar.');
        }
        $line = json_encode(['kind' => 'account', 'id' => $accountId, 'at' => Carbon::now()->toIso8601ZuluString(),
            'reason' => $reason], JSON_THROW_ON_ERROR)."\n";
        if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Löschregister nicht beschreibbar.');
        }
    }
}
