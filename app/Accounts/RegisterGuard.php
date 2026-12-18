<?php

namespace App\Accounts;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Wächter über Löschregister und Datenbank (#84, DB-Standard B3 Nr. 3 und 4): erkennt, dass die Datenbank aus einer
 * Sicherung zurückgespielt wurde, und hält Ident an, bis das Register angewendet ist.
 *
 * Zustand in der Datenbank (`ident_state`, eine Zeile): `state_id` (BA15), Zähler `register_entries`/`register_bytes`,
 * Wächterkennung `guard_nonce`. Neben dem Register liegt `<register>.state` mit der aktuellen und der vorherigen
 * Wächterkennung; `tick` (jede Minute) wechselt sie. Eine Sicherung der Datenbank trägt darum eine Kennung, die nach
 * spätestens zwei Minuten nicht mehr in der Datei steht (M3).
 *
 * - `ok`: Datei und Zähler gleich lang, Kennung passt, letzte Zeile lesbar.
 * - `pending` (nicht angewendet): Datei länger als der Zähler (L3) oder Kennung fremd (M3). `apply` behebt es.
 * - `broken`: Datei kürzer als der Zähler, fehlt, ist unlesbar oder der Schlüssel passt nicht (M4, L8). Nur Notfall
 *   (KONZEPT-NOTFALL N1/N3).
 *
 * Solange nicht `ok`: `/health` meldet `deletion_register` «fail» (503), die API antwortet mit 503, der Zeitplan ausser
 * `tick` ruht und Zustellungen an Module warten (M1).
 */
final class RegisterGuard
{
    public const TABLE = 'ident_state';

    public const OK = 'ok';

    public const PENDING = 'pending';

    public const BROKEN = 'broken';

    public function __construct(private readonly DeletionRegister $register) {}

    /** Zeile des Zustands; legt sie an, falls sie fehlt (frische Datenbank). */
    public static function state(): stdClass
    {
        $row = DB::table(self::TABLE)->where('id', 1)->first();
        if ($row === null) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'state_id' => (string) Str::uuid(), 'register_entries' => 0,
                'register_bytes' => 0, 'guard_nonce' => null, 'register_applied_at' => null,
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $row = DB::table(self::TABLE)->where('id', 1)->first()
                ?? throw new RuntimeException('Zustand von Ident nicht lesbar.');
        }

        return $row;
    }

    public static function stateId(): string
    {
        return (string) self::state()->state_id;
    }

    /** Neue `state_id` (BA15) von Hand, ohne das Register anzuwenden. */
    public static function renewStateId(): string
    {
        self::state();
        $stateId = (string) Str::uuid();
        DB::table(self::TABLE)->where('id', 1)->update(['state_id' => $stateId, 'updated_at' => Carbon::now()]);

        return $stateId;
    }

    /** Ident darf arbeiten (Zeitplan, Zustellung, API). */
    public function applied(): bool
    {
        return $this->status() === self::OK;
    }

    public function status(): string
    {
        try {
            $state = self::state();
            $file = $this->readStateFile();
            $bytes = $this->register->bytes();
            $stored = (int) $state->register_bytes;
            if ($bytes !== $stored) {
                [$bytes, $stored] = $this->settled();
            }
            if ($bytes < $stored || ! $this->register->lastLineReadable()) {
                return self::BROKEN;
            }
            if ($bytes > $stored) {
                return self::PENDING;
            }
            if ($state->guard_nonce === null) {
                // frische Datenbank oder erster Start nach #84: ohne Datei einrichten, mit fremder Datei anwenden
                return $file === null ? self::OK : self::PENDING;
            }
            if ($file === null) {
                return self::BROKEN;
            }

            return in_array($state->guard_nonce, $file, true) ? self::OK : self::PENDING;
        } catch (Throwable) {
            return self::BROKEN;
        }
    }

    /**
     * Datei und Zähler mit geteilter Sperre auf `ident_state` lesen: Eine laufende Löschung hält die Zeile bis zum
     * Commit gesperrt, danach stimmen Datei und Zähler wieder überein. Wartet höchstens 3 Sekunden (PostgreSQL);
     * ist die Sperre dann noch belegt, gilt eine längere Datei als laufende Löschung, nicht als Zurückspielen.
     *
     * @return array{int, int} Byte der Datei und laut Zähler
     */
    private function settled(): array
    {
        try {
            return DB::transaction(function () {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement("SET LOCAL lock_timeout = '3s'");
                }
                $state = DB::table(self::TABLE)->where('id', 1)->sharedLock()->first()
                    ?? throw new RuntimeException('Zustand von Ident nicht lesbar.');

                return [$this->register->bytes(), (int) $state->register_bytes];
            });
        } catch (QueryException) {
            // Sperre belegt: eine Löschung läuft noch. Als übereinstimmend werten; `tick` prüft in einer Minute erneut
            $stored = (int) self::state()->register_bytes;

            return [min($this->register->bytes(), $stored), $stored];
        }
    }

    /**
     * Neue Wächterkennung in Datei und Datenbank (jede Minute über `tick`). Erst die Datei (aktuelle und vorherige
     * Kennung), dann die Datenbank: Ein Leser sieht nie eine Kennung, die in der Datei fehlt.
     */
    public function rotate(): void
    {
        $state = self::state();
        $nonce = Str::random(40);
        $file = $this->readStateFile();
        $previous = $state->guard_nonce ?? ($file[0] ?? null);
        $this->writeStateFile($nonce, is_string($previous) ? $previous : null);
        DB::table(self::TABLE)->where('id', 1)->update(['guard_nonce' => $nonce, 'updated_at' => Carbon::now()]);
    }

    /**
     * Nach dem Anwenden: unter Sperre Zähler auf die Datei setzen (auch Einträge, die während des Anwendens regulär
     * dazukamen), neue `state_id` (BA15) und neue Wächterkennung.
     */
    public function markApplied(): string
    {
        return DB::transaction(function () {
            self::state();
            DB::table(self::TABLE)->where('id', 1)->lockForUpdate()->first();
            $stateId = (string) Str::uuid();
            $nonce = Str::random(40);
            $this->writeStateFile($nonce, null);
            DB::table(self::TABLE)->where('id', 1)->update(['state_id' => $stateId,
                'register_entries' => $this->register->lineCount(), 'register_bytes' => $this->register->bytes(),
                'guard_nonce' => $nonce, 'register_applied_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

            return $stateId;
        });
    }

    public function stateFilePath(): string
    {
        return $this->register->path().'.state';
    }

    /** @return ?list<string> aktuelle und vorherige Kennung, null ohne Datei */
    private function readStateFile(): ?array
    {
        $path = $this->stateFilePath();
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data) || ! is_string($data['current'] ?? null)) {
            throw new RuntimeException('Wächterdatei des Löschregisters unlesbar.');
        }

        $previous = $data['previous'] ?? null;

        return is_string($previous) ? [$data['current'], $previous] : [$data['current']];
    }

    private function writeStateFile(string $current, ?string $previous): void
    {
        $path = $this->stateFilePath();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Wächterdatei des Löschregisters nicht beschreibbar.');
        }
        $tmp = $path.'.tmp';
        $json = json_encode(['current' => $current, 'previous' => $previous], JSON_THROW_ON_ERROR);
        if (@file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || ! @chmod($tmp, 0600) || ! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Wächterdatei des Löschregisters nicht beschreibbar.');
        }
    }
}
