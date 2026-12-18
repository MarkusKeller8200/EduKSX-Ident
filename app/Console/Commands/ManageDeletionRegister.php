<?php

namespace App\Console\Commands;

use App\Accounts\DeletionRegister;
use App\Accounts\RegisterApplier;
use App\Accounts\RegisterGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Löschregister (#84, DB-Standard B3):
 *
 *     php artisan ident:deletion-register status          Zustand: ok, nicht angewendet oder defekt
 *     php artisan ident:deletion-register tick            (jede Minute geplant) anwenden, falls nötig, sonst Wächterkennung wechseln
 *     php artisan ident:deletion-register apply           von Hand anwenden (Betreiberkennung)
 *     php artisan ident:deletion-register renew-state     neue state_id von Hand (Betreiberkennung; Bestandsabgleich BA15, #92)
 *     php artisan ident:deletion-register encrypt-legacy  Klartextzeilen einmalig verschlüsseln (Betreiberkennung, nur nach php artisan down)
 *
 * Ausgaben und Protokoll nur mit Anzahlen, keine Konto-IDs.
 */
final class ManageDeletionRegister extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:deletion-register {action : status, tick, apply, renew-state, encrypt-legacy}
        {--operator= : Kürzel der Betreiberperson (apply, renew-state, encrypt-legacy; sonst IDENT_OPERATOR)}';

    protected $description = 'Löschregister prüfen, nach dem Zurückspielen anwenden oder Klartextzeilen verschlüsseln';

    public function handle(RegisterGuard $guard, RegisterApplier $applier, DeletionRegister $register): int
    {
        return match ((string) $this->argument('action')) {
            'status' => $this->status($guard, $register),
            'tick' => $this->tick($guard, $applier),
            'apply' => $this->apply($applier),
            'renew-state' => $this->renewState(),
            'encrypt-legacy' => $this->encryptLegacy($register),
            default => $this->reject('Unbekannte Aktion «'.$this->argument('action').'».'),
        };
    }

    private function status(RegisterGuard $guard, DeletionRegister $register): int
    {
        $status = $guard->status();
        $state = RegisterGuard::state();
        $this->line('Zustand: '.match ($status) {
            RegisterGuard::OK => 'angewendet',
            RegisterGuard::PENDING => 'nicht angewendet (Sicherung zurückgespielt?)',
            default => 'defekt (fehlt, gekürzt, unlesbar oder Schlüssel falsch)',
        });
        $this->line('Einträge laut Datenbank: '.$state->register_entries);
        $this->line('Verschlüsselt: '.($register->encrypts() ? 'ja, Schlüssel '.$register->keyId() : 'nein'));
        $this->line('Zuletzt angewendet: '.($state->register_applied_at ?? '–'));

        return $status === RegisterGuard::OK ? self::SUCCESS : self::FAILURE;
    }

    private function tick(RegisterGuard $guard, RegisterApplier $applier): int
    {
        // ein Lauf zugleich, auch über mehrere Prozesse
        $result = Cache::lock('ident-deletion-register', 600)->get(function () use ($guard, $applier) {
            $status = $guard->status();
            if ($status === RegisterGuard::BROKEN) {
                Log::critical('ident.register.broken');
                $this->error('Löschregister defekt: Notfallablauf (BETRIEB.md §10).');

                return self::FAILURE;
            }
            if ($status === RegisterGuard::PENDING) {
                return $this->runApply($applier) === null ? self::FAILURE : self::SUCCESS;
            }
            $guard->rotate();

            return self::SUCCESS;
        });

        return is_int($result) ? $result : self::SUCCESS;   // Sperre belegt: der andere Lauf erledigt es
    }

    private function apply(RegisterApplier $applier): int
    {
        if ($this->operator() === null) {
            return self::FAILURE;
        }

        $result = Cache::lock('ident-deletion-register', 600)->get(function () use ($applier) {
            $counts = $this->runApply($applier);
            if ($counts === null) {
                return self::FAILURE;
            }
            $this->audit('deletion_register.applied', null, $counts);

            return self::SUCCESS;
        });

        return is_int($result) ? $result : $this->reject('Läuft bereits.');
    }

    /** @return ?array{entries: int, deleted: int, skipped: int} null bei Fehler (Meldung ausgegeben) */
    private function runApply(RegisterApplier $applier): ?array
    {
        try {
            $result = $applier->apply();
        } catch (Throwable $e) {
            Log::critical('ident.register.apply_failed', ['exception' => $e::class]);
            $this->reject('Anwenden gescheitert (Schlüssel oder Datei prüfen, BETRIEB.md §10).');

            return null;
        }
        $this->info("Angewendet: {$result['entries']} Einträge, {$result['deleted']} Konten gelöscht, {$result['skipped']} übersprungen.");

        return ['entries' => $result['entries'], 'deleted' => $result['deleted'], 'skipped' => $result['skipped']];
    }

    /**
     * Neue `state_id` ohne Anwenden (#92, BA15), etwa wenn andere Daten von Ident zurückgespielt wurden: Die Module wenden
     * im laufenden Abgleich dann nichts an und beginnen neu.
     */
    private function renewState(): int
    {
        if ($this->operator() === null) {
            return self::FAILURE;
        }
        RegisterGuard::renewStateId();
        $this->audit('state.renewed');
        $this->info('Neue state_id gesetzt.');

        return self::SUCCESS;
    }

    private function encryptLegacy(DeletionRegister $register): int
    {
        if ($this->operator() === null) {
            return self::FAILURE;
        }
        try {
            $count = $register->encryptLegacy();
        } catch (RuntimeException $e) {
            return $this->reject('Verschlüsseln gescheitert: '.$e->getMessage());   // feste Texte aus DeletionRegister
        } catch (Throwable $e) {
            return $this->reject('Verschlüsseln gescheitert ('.$e::class.').');
        }
        $this->audit('deletion_register.encrypted', null, ['lines' => $count]);
        $this->info("{$count} Zeilen verschlüsselt.");

        return self::SUCCESS;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
