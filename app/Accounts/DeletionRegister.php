<?php

namespace App\Accounts;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Löschregister von Ident (DB-Standard B3): Jede endgültige Löschung eines Kontos wird ausserhalb der Datenbank
 * angehängt, damit eine zurückgespielte Sicherung gelöschte Personen nicht wiederbelebt. Eine Zeile je Löschung mit
 * Art, Konto-UUID, Zeitpunkt und Grund – keine Personendaten (kein Name, keine E-Mail, kein `subject`).
 *
 * Verschlüsselung (#84, L1): Mit `IDENT_DELETION_REGISTER_KEY` (32 Byte, getrennt von `APP_KEY` und vom Register
 * abgelegt) wird jede Zeile einzeln mit AES-256-GCM verschlüsselt: `enc1:<Schlüssel-ID>:<Nutzlast>`. In Produktion
 * Pflicht. Ältere Klartextzeilen (JSON, seit #83) bleiben lesbar; `ident:deletion-register encrypt-legacy` schreibt die
 * Datei einmalig verschlüsselt neu.
 *
 * Zähler (#84, L2): Jeder Eintrag erhöht in der Transaktion der Löschung `ident_state.register_entries` und
 * `register_bytes`. Weicht die Datei davon ab, prüft der `RegisterGuard`, ob die Datenbank aus einer älteren Sicherung
 * stammt.
 *
 * Ablage nur anhängend unter `ident.deletion_register` (Betrieb: `/opt/eduksx/loeschregister/ident/`, ausserhalb
 * `data/`, KONZEPT-SELBSTHOSTING 4.3a). Gelingt das Schreiben nicht, wirft die Methode: Die Löschung wird dann mit der
 * Transaktion zurückgerollt und beim nächsten Lauf wiederholt. Der Eintrag entsteht vor dem Commit: Scheitert dieser,
 * steht ein noch lebendes Konto im Register (lieber verwerfen als wiederbeleben); der `RegisterGuard` meldet dann
 * «nicht angewendet», und wer das Register anwendet, prüft vor dem Löschen den Grund und ob das Konto inzwischen
 * verknüpft ist.
 *
 * In Produktion muss `IDENT_DELETION_REGISTER` gesetzt sein; der Ersatz unter `storage/` läge in der Sicherung der
 * Anwendung (B3 Nr. 2). Die Datei hat die Rechte 0600.
 */
final class DeletionRegister
{
    public const REASON_UNLINKED = 'unlinked_expired';

    /** Vorschlag oder angenommene Einladung abgelehnt, danach zu keiner Organisation gekommen (#150) */
    public const REASON_UNASSIGNED = 'unassigned_expired';

    public const REASON_ZITADEL_REMOVED = 'zitadel_user_removed';

    private const PREFIX = 'enc1:';

    /** Ablageort des Registers; in Produktion Pflicht. */
    public function path(): string
    {
        $path = config('ident.deletion_register');
        if (! is_string($path) || $path === '') {
            if (app()->isProduction()) {
                throw new RuntimeException('Löschregister nicht eingerichtet: IDENT_DELETION_REGISTER setzen.');
            }
            $path = storage_path('app/loeschregister/register.jsonl');
        }

        return $path;
    }

    /** Konto eintragen; innerhalb der Transaktion der Löschung. */
    public function account(string $accountId, string $reason): void
    {
        $line = $this->encode(['kind' => 'account', 'id' => $accountId, 'at' => Carbon::now()->toIso8601ZuluString(),
            'reason' => $reason])."\n";
        // Zuerst die Zeile `ident_state` sperren (bis zum Commit), dann anhängen und zählen: Wer den Zustand mit Sperre
        // liest (RegisterGuard::settled, markApplied), sieht nie eine laufende Löschung als Zurückspielen
        RegisterGuard::state();
        DB::table(RegisterGuard::TABLE)->where('id', 1)->lockForUpdate()->first();
        $this->append($line);
        DB::table(RegisterGuard::TABLE)->where('id', 1)->incrementEach(['register_entries' => 1, 'register_bytes' => strlen($line)]);
    }

    /** Grösse der Datei in Byte (0, wenn es sie noch nicht gibt). */
    public function bytes(): int
    {
        $path = $this->path();
        clearstatcache(true, $path);

        return is_file($path) ? (int) filesize($path) : 0;
    }

    /**
     * Alle Einträge lesen. Wirft bei unlesbaren Zeilen oder falschem Schlüssel.
     *
     * @return list<array{kind: string, id: string, at: string, reason: string}>
     */
    public function entries(): array
    {
        $path = $this->path();
        if (! is_file($path)) {
            return [];
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Löschregister nicht lesbar.');
        }
        $entries = [];
        $encrypted = false;
        try {
            while (($line = fgets($handle)) !== false) {
                $line = rtrim($line, "\n");
                if ($line === '') {
                    continue;
                }
                // Klartext nur vor der ersten verschlüsselten Zeile (Bestand vor #84); danach untergeschoben (M7)
                $isEncrypted = str_starts_with($line, self::PREFIX);
                if (! $isEncrypted && $encrypted && app()->isProduction()) {
                    throw new RuntimeException('Löschregister: Klartextzeile nach verschlüsselten Zeilen.');
                }
                $encrypted = $encrypted || $isEncrypted;
                $entries[] = $this->decode($line);
            }
        } finally {
            fclose($handle);
        }

        return $entries;
    }

    /**
     * Prüfen, ob die letzte Zeile mit dem eingestellten Schlüssel lesbar ist (günstig, für /health). Klartextzeilen aus
     * der Zeit vor #84 gelten als lesbar.
     */
    public function lastLineReadable(): bool
    {
        $path = $this->path();
        $size = $this->bytes();
        if ($size === 0) {
            return true;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $read = max(1, min($size, 8192));
            fseek($handle, -$read, SEEK_END);
            $tail = rtrim((string) fread($handle, $read), "\n");
            $last = substr($tail, (int) strrpos("\n".$tail, "\n"));
            $this->decode($last);

            // Klartext am Ende, aber verschlüsselt am Anfang: untergeschoben (M7)
            return str_starts_with($last, self::PREFIX) || ! app()->isProduction() || $this->startsWithLegacy();
        } catch (Throwable) {
            return false;
        } finally {
            fclose($handle);
        }
    }

    /** Erste Zeile ist Klartext (vor #84): `encrypt-legacy` steht noch aus. */
    public function startsWithLegacy(): bool
    {
        $path = $this->path();
        if ($this->bytes() === 0) {
            return false;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $first = (string) fgets($handle);
        fclose($handle);

        return $first !== '' && ! str_starts_with($first, self::PREFIX);
    }

    /** Anzahl Zeilen (Einträge) in der Datei. */
    public function lineCount(): int
    {
        $path = $this->path();

        return is_file($path) ? count((array) file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
    }

    /** Anzahl Klartextzeilen (vor #84 geschrieben). */
    public function legacyLines(): int
    {
        $path = $this->path();
        if (! is_file($path)) {
            return 0;
        }
        $count = 0;
        foreach ((array) file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $count += str_starts_with((string) $line, self::PREFIX) ? 0 : 1;
        }

        return $count;
    }

    /**
     * Klartextzeilen einmalig verschlüsseln (L1, M7): Die Datei wird über eine Zwischendatei atomar ersetzt; der Zähler
     * `register_bytes` folgt. Nur im Wartungsmodus (`php artisan down`): Dann nimmt Ident keine Anfragen an und der
     * Zeitplan ruht, niemand hängt an die ersetzte Datei an. Gibt die Zahl der verschlüsselten Zeilen zurück.
     */
    public function encryptLegacy(): int
    {
        if ($this->encrypter() === null) {
            throw new RuntimeException('Schlüssel fehlt: IDENT_DELETION_REGISTER_KEY setzen.');
        }
        if (! app()->maintenanceMode()->active()) {
            throw new RuntimeException('Nur im Wartungsmodus: zuerst php artisan down.');
        }
        $converted = $this->legacyLines();
        if ($converted === 0) {
            return 0;
        }
        $path = $this->path();
        $out = '';
        foreach ($this->entries() as $entry) {
            $out .= $this->encode($entry)."\n";
        }
        $tmp = $path.'.tmp';
        if (@file_put_contents($tmp, $out, LOCK_EX) !== strlen($out) || ! @chmod($tmp, 0600)) {
            @unlink($tmp);
            throw new RuntimeException('Löschregister nicht beschreibbar.');
        }
        DB::transaction(function () use ($tmp, $path, $out) {
            $state = RegisterGuard::state();
            // ein Unterschied zwischen Datei und Zähler (nicht angewendet) bleibt erhalten
            $delta = (int) $state->register_bytes - $this->bytes();
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('Löschregister nicht beschreibbar.');
            }
            DB::table(RegisterGuard::TABLE)->where('id', 1)->update(['register_bytes' => max(0, strlen($out) + $delta)]);
        });

        return $converted;
    }

    public function encrypts(): bool
    {
        return $this->encrypter() !== null;
    }

    /** Gekürzte Kennung des Schlüssels (M7), damit ein falscher Schlüssel erkannt wird; verrät den Schlüssel nicht. */
    public function keyId(): ?string
    {
        $key = $this->key();

        return $key === null ? null : substr(hash('sha256', 'ident-deletion-register:'.$key), 0, 8);
    }

    /** @param  array<string, string>  $entry */
    private function encode(array $entry): string
    {
        $json = json_encode($entry, JSON_THROW_ON_ERROR);
        $encrypter = $this->encrypter();
        if ($encrypter === null) {
            if (app()->isProduction()) {
                throw new RuntimeException('Schlüssel des Löschregisters fehlt: IDENT_DELETION_REGISTER_KEY setzen.');
            }

            return $json;
        }

        return self::PREFIX.$this->keyId().':'.$encrypter->encryptString($json);
    }

    /** @return array{kind: string, id: string, at: string, reason: string} */
    private function decode(string $line): array
    {
        if (str_starts_with($line, self::PREFIX)) {
            $parts = explode(':', $line, 3);
            $encrypter = $this->encrypter();
            if (count($parts) !== 3 || $encrypter === null || $parts[1] !== $this->keyId()) {
                throw new RuntimeException('Löschregister: Schlüssel fehlt oder passt nicht.');
            }
            $line = $encrypter->decryptString($parts[2]);
        }
        $entry = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
        if (! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['reason'] ?? null)) {
            throw new RuntimeException('Löschregister: unlesbare Zeile.');
        }

        /** @var array{kind: string, id: string, at: string, reason: string} $entry */
        return $entry;
    }

    private function append(string $line): void
    {
        $path = $this->path();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Löschregister nicht beschreibbar.');
        }
        $new = ! is_file($path);
        if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Löschregister nicht beschreibbar.');
        }
        if ($new) {
            @chmod($path, 0600);
        }
    }

    private function key(): ?string
    {
        $key = config('ident.deletion_register_key');
        if (! is_string($key) || $key === '') {
            return null;
        }
        if (str_starts_with($key, 'base64:')) {
            $key = (string) base64_decode(substr($key, 7), true);
        }
        if (strlen($key) !== 32) {
            throw new RuntimeException('IDENT_DELETION_REGISTER_KEY muss 32 Byte lang sein (base64:…).');
        }

        return $key;
    }

    private function encrypter(): ?Encrypter
    {
        $key = $this->key();

        return $key === null ? null : new Encrypter($key, 'aes-256-gcm');
    }
}
