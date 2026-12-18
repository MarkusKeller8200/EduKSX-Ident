<?php

namespace App\Modules;

use App\Access\AccessRegister;
use App\Models\ConnectedModule;
use Illuminate\Support\Carbon;

/**
 * Modulverzeichnis (#8, Plattform S4/S5): Module nur mit Schlüssel aus dem Modulregister und gültigem Steckbrief
 * anlegen, Steckbrief auffrischen, Signaturschlüssel wechseln (zwei gültige bis zum Abschluss), aktivieren und
 * deaktivieren. Neue Schlüssel werden nur einmal zurückgegeben (Ausgabe an die Betreiberin des Moduls).
 */
final class ModuleDirectory
{
    public function __construct(private readonly ManifestFetcher $fetcher, private readonly UrlGuard $guard,
        private readonly AccessRegister $access) {}

    /** @return array{0: ConnectedModule, 1: string} Modul und neuer Signaturschlüssel */
    public function register(string $key, string $baseUrl, ?string $webhookUrl = null): array
    {
        if (! in_array($key, $this->registeredKeys(), true)) {
            throw new ModuleRejected("Modulschlüssel «{$key}» steht nicht im Modulregister.");
        }
        if (ConnectedModule::findByKey($key) !== null) {
            throw new ModuleRejected("Modul «{$key}» ist schon angeschlossen.");
        }
        $baseUrl = rtrim($baseUrl, '/');
        $webhookUrl ??= $baseUrl.'/'.ltrim((string) config('ident.modules.webhook_path', 'api/v1/platform-events'), '/');
        $this->guard->check($webhookUrl);
        $manifest = $this->fetcher->fetch($key, $baseUrl);
        $secret = self::newKey();
        $module = ConnectedModule::query()->create([
            'module_key' => $key,
            'base_url' => $baseUrl,
            'webhook_url' => $webhookUrl,
            'signing_key' => $secret,
            'active' => true,
            'manifest' => $manifest,
            'manifest_fetched_at' => Carbon::now(),
        ]);
        $this->access->record($module);   // Register der Rechte (E24); Freigabe erst mit approve-access

        return [$module, $secret];
    }

    /** Steckbrief neu abrufen; bei einem Fehler bleibt der letzte gültige stehen. */
    public function refresh(ConnectedModule $module): ConnectedModule
    {
        $module->manifest = $this->fetcher->fetch($module->module_key, $module->base_url);
        $module->manifest_fetched_at = Carbon::now();
        $module->save();
        $this->access->record($module);   // neue Fassung wartet auf die Freigabe (E74)

        return $module;
    }

    /** Neuer Schlüssel; der bisherige gilt weiter, bis finishRotation() den Wechsel abschliesst. */
    public function rotateKey(ConnectedModule $module): string
    {
        if ($module->signing_key_previous !== null) {
            throw new ModuleRejected("Bei «{$module->module_key}» läuft schon ein Schlüsselwechsel; zuerst abschliessen.");
        }
        $secret = self::newKey();
        $module->signing_key_previous = $module->signing_key;
        $module->signing_key = $secret;
        $module->signing_key_rotated_at = Carbon::now();
        $module->save();

        return $secret;
    }

    public function finishRotation(ConnectedModule $module): ConnectedModule
    {
        if ($module->signing_key_previous === null) {
            throw new ModuleRejected("Bei «{$module->module_key}» läuft kein Schlüsselwechsel.");
        }
        $module->signing_key_previous = null;
        $module->signing_key_rotated_at = null;
        $module->save();

        return $module;
    }

    public function setActive(ConnectedModule $module, bool $active): ConnectedModule
    {
        $module->active = $active;
        $module->save();

        return $module;
    }

    /**
     * Abgelaufene Schlüsselwechsel abschliessen (#76; täglich mit dem Auffrischen).
     *
     * @return list<string> Modulschlüssel
     */
    public function expireRotations(): array
    {
        $done = [];
        foreach (ConnectedModule::query()->whereNotNull('signing_key_previous')->get() as $module) {
            if ($module->rotationExpired()) {
                $this->finishRotation($module);
                $done[] = $module->module_key;
            }
        }

        return $done;
    }

    /** @return list<string> */
    public function registeredKeys(): array
    {
        return array_values(array_filter((array) config('ident.modules.register', []), 'is_string'));
    }

    private static function newKey(): string
    {
        return bin2hex(random_bytes(32));
    }
}
