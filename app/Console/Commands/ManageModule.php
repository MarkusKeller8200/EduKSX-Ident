<?php

namespace App\Console\Commands;

use App\Models\ConnectedModule;
use App\Modules\ModuleDirectory;
use App\Modules\ModuleRejected;
use Illuminate\Console\Command;

/**
 * Modulverzeichnis pflegen (#8):
 *
 *     php artisan ident:module add glossary --url=https://glossary.eduksx.ch [--webhook=…]
 *     php artisan ident:module list | show glossary | refresh [glossary]
 *     php artisan ident:module rotate-key glossary | finish-rotation glossary
 *     php artisan ident:module deactivate glossary | activate glossary
 */
final class ManageModule extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:module {action : add, list, show, refresh, rotate-key, finish-rotation, deactivate, activate}
        {module? : Modulschlüssel aus dem Modulregister} {--url= : Basisadresse (add)} {--webhook= : Webhook-Ziel (add, sonst Basisadresse + Empfangspfad)}
        {--operator= : Kürzel der Betreiberperson (sonst IDENT_OPERATOR; nicht für list, show, refresh)}';

    protected $description = 'Angeschlossene Module mit Steckbrief registrieren, auffrischen, Schlüssel wechseln, (de)aktivieren';

    public function handle(ModuleDirectory $directory): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['list', 'show', 'refresh'], true) && $this->operator() === null) {
            return self::INVALID;
        }
        try {
            return match ($action) {
                'add' => $this->add($directory),
                'list' => $this->list(),
                'refresh' => $this->refresh($directory),
                'show' => $this->show($this->module()),
                'rotate-key' => $this->rotate($directory),
                'finish-rotation' => $this->done($directory->finishRotation($this->module()), 'rotation_finished', 'Schlüsselwechsel abgeschlossen; nur noch der neue Schlüssel gilt.'),
                'deactivate' => $this->done($directory->setActive($this->module(), false), 'deactivated', 'Deaktiviert: keine Ereignisse mehr an dieses Modul.'),
                'activate' => $this->done($directory->setActive($this->module(), true), 'activated', 'Aktiviert.'),
                default => $this->reject("Unbekannte Aktion «{$action}»."),
            };
        } catch (ModuleRejected $e) {
            return $this->reject($e->getMessage());
        }
    }

    private function add(ModuleDirectory $directory): int
    {
        $url = (string) $this->option('url');
        if ($url === '') {
            return $this->reject('--url fehlt (Basisadresse des Moduls).');
        }
        $webhook = $this->option('webhook');
        [$module, $secret] = $directory->register($this->key(), $url, is_string($webhook) && $webhook !== '' ? $webhook : null);
        $this->audit('module.added', null, ['module' => $module->module_key]);
        $this->show($module);

        return $this->printSecret('Signaturschlüssel (im Modul als EDUKSX_EVENTS_KEYS eintragen):', $secret);
    }

    private function rotate(ModuleDirectory $directory): int
    {
        $module = $this->module();
        $secret = $directory->rotateKey($module);
        $this->audit('module.key_rotated', null, ['module' => $module->module_key]);
        $days = (int) config('ident.modules.rotation_days', 7);

        return $this->printSecret("Neuer Schlüssel (der bisherige gilt bis «finish-rotation», höchstens {$days} Tage):", $secret);
    }

    private function list(): int
    {
        $rows = ConnectedModule::query()->orderBy('module_key')->get()->map(fn (ConnectedModule $m) => [
            $m->module_key, $m->active ? 'aktiv' : 'inaktiv', $m->base_url, count($m->roles()), count($m->eventsConsumed()),
            $m->signing_key_previous === null ? '–' : ($m->rotationExpired() ? 'abgelaufen' : 'läuft seit '.$m->signing_key_rotated_at?->diffForHumans()), $m->manifest_fetched_at?->toIso8601String() ?? '–',
        ]);
        $this->table(['Modul', 'Status', 'Basisadresse', 'Rollen', 'Abos', 'Schlüsselwechsel', 'Steckbrief'], $rows->all());

        return self::SUCCESS;
    }

    private function refresh(ModuleDirectory $directory): int
    {
        // Zuerst abgelaufene Wechsel abschliessen, dann laden: sonst wären die Module veraltet (lock_version).
        foreach ($directory->expireRotations() as $key) {
            $this->line("{$key}: Schlüsselwechsel nach Ablauf der Frist abgeschlossen.");
        }
        $modules = $this->argument('module') !== null ? [$this->module()] : ConnectedModule::query()->active()->orderBy('module_key')->get()->all();
        $failed = 0;
        foreach ($modules as $module) {
            try {
                $directory->refresh($module);
                $this->line("{$module->module_key}: Steckbrief aufgefrischt.");
            } catch (ModuleRejected $e) {
                $failed++;
                $this->error("{$module->module_key}: {$e->getMessage()} Der letzte gültige Steckbrief bleibt.");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function show(ConnectedModule $m): int
    {
        $this->line("Modul:        {$m->module_key} (".($m->active ? 'aktiv' : 'inaktiv').')');
        $this->line("Basisadresse: {$m->base_url}");
        $this->line('Webhook:      '.($m->webhook_url ?? '–'));
        $this->line('Rollen:       '.(implode(', ', $m->roles()) ?: '–'));
        $this->line('Abonniert:    '.(implode(', ', $m->eventsConsumed()) ?: '–'));
        $this->line('Schlüssel:    '.($m->signing_key_previous !== null ? 'Wechsel läuft (zwei gültig)' : 'einer gültig'));

        return self::SUCCESS;
    }

    private function printSecret(string $label, string $secret): int
    {
        $this->warn($label);
        $this->line($secret);
        $this->warn('Wird nur jetzt angezeigt; sicher übergeben, nicht in Tickets oder Chats ablegen.');

        return self::SUCCESS;
    }

    private function done(ConnectedModule $module, string $action, string $message): int
    {
        $this->audit("module.{$action}", null, ['module' => $module->module_key]);
        $this->info("{$module->module_key}: {$message}");

        return self::SUCCESS;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    private function key(): string
    {
        $key = $this->argument('module');
        if (! is_string($key) || $key === '') {
            throw new ModuleRejected('Modulschlüssel fehlt.');
        }

        return $key;
    }

    private function module(): ConnectedModule
    {
        $key = $this->key();

        return ConnectedModule::findByKey($key) ?? throw new ModuleRejected("Modul «{$key}» ist nicht angeschlossen.");
    }
}
