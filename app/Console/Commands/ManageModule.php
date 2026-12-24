<?php

namespace App\Console\Commands;

use App\Access\AccessRegister;
use App\Access\RoleAssignments;
use App\Instances\LoginServiceClients;
use App\Models\Account;
use App\Models\ClientBinding;
use App\Models\ConnectedModule;
use App\Models\ModuleAccessManifest;
use App\Modules\ModuleDirectory;
use App\Modules\ModuleRejected;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Modulverzeichnis pflegen (#8):
 *
 *     php artisan ident:module add glossary --url=https://glossary.eduksx.ch [--webhook=…]
 *     php artisan ident:module list | show glossary | refresh [glossary]
 *     php artisan ident:module issue-key glossary   (erster Schlüssel eines im Portal erfassten Moduls, #188)
 *     php artisan ident:module rotate-key glossary | finish-rotation glossary
 *     php artisan ident:module approve-access glossary --fingerprint=<Fassung> [--by=<Konto> --order=<Referenz>]
 *     php artisan ident:module confirm-access glossary --fingerprint=<Fassung> --by=<anderes Konto> --order=<Referenz>   (#173)
 *     php artisan ident:module reject-access glossary --fingerprint=<Fassung> --order=<Referenz> [--by=<Konto>]
 *     php artisan ident:module deactivate glossary | activate glossary
 */
final class ManageModule extends Command
{
    use RequiresOperator;

    protected $signature = 'ident:module {action : add, list, show, refresh, issue-key, rotate-key, finish-rotation, deactivate, activate, approve-access, confirm-access, reject-access, set-client}
        {module? : Modulschlüssel aus dem Modulregister} {--url= : Basisadresse (add)} {--webhook= : Webhook-Ziel (add, sonst Basisadresse + Empfangspfad)}
        {--fingerprint= : Fassung des Berechtigungsmanifests (approve-access, confirm-access, reject-access)} {--by= : Handelndes Konto, wenn eine Plattformrolle geschützte Rechte gewinnt} {--order= : Referenz des Auftrags dazu} {--client-id= : Client-ID der Anwendung in Zitadel (set-client)}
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
                'issue-key' => $this->issue($directory),
                'rotate-key' => $this->rotate($directory),
                'finish-rotation' => $this->done($directory->finishRotation($this->module()), 'rotation_finished', 'Schlüsselwechsel abgeschlossen; nur noch der neue Schlüssel gilt.'),
                'deactivate' => $this->done($directory->setActive($this->module(), false), 'deactivated', 'Deaktiviert: keine Ereignisse mehr an dieses Modul.'),
                'activate' => $this->done($directory->setActive($this->module(), true), 'activated', 'Aktiviert.'),
                'approve-access' => $this->approveAccess(),
                'confirm-access', 'reject-access' => $this->decideAccess($action === 'confirm-access'),
                'set-client' => $this->setClient(),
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
        $this->audit('module.added', null, ['module' => $module->module_key, 'url' => $module->base_url]);
        $this->show($module);

        return $this->printSecret('Signaturschlüssel (im Modul als EDUKSX_EVENTS_KEYS eintragen):', $secret);
    }

    private function issue(ModuleDirectory $directory): int
    {
        $module = $this->module();
        $this->line("Basisadresse: {$module->base_url}");
        $this->line('Webhook:      '.$module->webhook_url);
        if ($module->key_pending) {
            // Kontrolle ausserhalb des Portals: Dorthin gehen die Ereignisse mit Personendaten
            if (! $this->confirm('Gehört diese Adresse zum Modul?')) {
                return $this->reject('Kein Schlüssel ausgestellt. Die Adresse lässt sich im Portal berichtigen: Modul nochmals erfassen.');
            }
            $directory->refresh($module);
        }
        $secret = $directory->issueKey($module);
        $this->audit('module.key_issued', null, ['module' => $module->module_key, 'url' => $module->base_url]);
        $this->line('Danach einschalten: ident:module activate '.$module->module_key.' oder im Portal.');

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

    /** Fassung des Berechtigungsmanifests freigeben (E24, E74); ohne --fingerprint die wartenden zeigen. */
    private function approveAccess(): int
    {
        $module = $this->module();
        $register = app(AccessRegister::class);
        $fingerprint = (string) $this->option('fingerprint');
        if ($fingerprint === '') {
            foreach ($register->pending($module) as $p) {
                $this->line("wartet: {$p->fingerprint} (seit {$p->created_at?->toIso8601String()}, ".count((array) ($p->access['abilities'] ?? [])).' Rechte)');
            }

            return $this->reject('--fingerprint fehlt (eine der wartenden Fassungen).');
        }
        try {
            $release = ModuleAccessManifest::query()->where('module_id', $module->id)->where('fingerprint', $fingerprint)->first();
            if ($release === null) {
                return $this->reject('Diese Fassung kennt das Register nicht.');
            }
            $gains = $register->platformGains($module, $release);
            if ($gains !== []) {
                return $this->requestAccess($module, $fingerprint, $gains);
            }
            $register->approve($module, $fingerprint, (string) $this->operatorId);
        } catch (ProblemException $e) {
            return $this->reject($e->getMessage());
        }
        $this->audit('module.access_approved', null, ['module' => $module->module_key, 'fingerprint' => $fingerprint]);
        $this->info("{$module->module_key}: Berechtigungsmanifest {$fingerprint} freigegeben.");

        return self::SUCCESS;
    }

    /**
     * Neue geschützte Rechte oder neue fachliche Kennzeichnung einer Plattformrolle (#173, #177, FS9): nur ein Antrag, eine zweite Person bestätigt.
     *
     * @param  array<string, list<string>>  $gains
     */
    private function requestAccess(ConnectedModule $module, string $fingerprint, array $gains): int
    {
        foreach ($gains as $role => $abilities) {
            $this->line("Plattformrolle «{$role}» gewinnt: ".implode(', ', $abilities));
        }
        [$by, $order] = $this->acting();
        if ($by === null || $order === null) {
            return $this->reject('Das braucht eine zweite Person: --by=<Konto> und --order=<Referenz> angeben (FS9).');
        }
        $details = ['module' => $module->module_key, 'fingerprint' => $fingerprint, 'by' => $by->id, 'order' => $order, 'roles' => array_keys($gains), 'marked' => AccessRegister::marked($gains)];
        try {
            app(AccessRegister::class)->request($module, $fingerprint, $by, (string) $this->operatorId);
        } catch (ProblemException $e) {
            $this->audit('module.access_requested', null, [...$details, 'result' => 'denied']);

            throw $e;
        }
        $this->audit('module.access_requested', null, $details);
        $this->info('Beantragt; die Fassung gilt noch nicht. Bestätigen: confirm-access mit anderem Konto und anderem Kürzel, ohne eine dieser Rollen.');

        return self::SUCCESS;
    }

    private function decideAccess(bool $confirm): int
    {
        $module = $this->module();
        $fingerprint = (string) $this->option('fingerprint');
        [$by, $order] = $this->acting();
        if ($order === null || ($confirm && $by === null)) {
            return $this->reject($confirm ? '--by=<Konto> und --order=<Referenz> fehlen oder sind ungültig.' : '--order=<Referenz> fehlt oder ist ungültig.');
        }
        $event = $confirm ? 'module.access_approved' : 'module.access_rejected';
        $details = ['module' => $module->module_key, 'fingerprint' => preg_match('/^[0-9a-f]{64}$/', $fingerprint) === 1 ? $fingerprint : null, 'by' => $by?->id, 'order' => $order];
        try {
            if ($by !== null && $confirm) {
                $details += app(AccessRegister::class)->confirm($module, $fingerprint, $by, (string) $this->operatorId);
            } else {
                app(AccessRegister::class)->reject($module, $fingerprint);
            }
        } catch (ProblemException $e) {
            $this->audit($event, null, [...$details, 'result' => 'denied']);

            return $this->reject($e->getMessage());
        }
        $this->audit($event, null, $details);
        $this->info($confirm ? 'Bestätigt; die Fassung gilt.' : 'Antrag abgelehnt.');

        return self::SUCCESS;
    }

    /** @return array{0: ?Account, 1: ?string} handelndes Konto und Auftrag */
    private function acting(): array
    {
        [$id, $order] = [$this->option('by'), (string) $this->option('order')];

        return [is_string($id) && Str::isUuid($id) ? Account::query()->find($id) : null, preg_match(RoleAssignments::REFERENCE, $order) === 1 ? $order : null];
    }

    /** Client-ID der Anwendung des Moduls in Zitadel (E22): Anmeldungen damit erhalten Claims für dieses Modul. */
    private function setClient(): int
    {
        $module = $this->module();
        $client = (string) $this->option('client-id');
        if (preg_match('/^[A-Za-z0-9@._-]{1,100}$/', $client) !== 1) {
            return $this->reject('--client-id fehlt oder ist ungültig.');
        }
        $other = ConnectedModule::query()->where('oidc_client_id', $client)->whereKeyNot($module->id)->first();
        if ($other !== null) {
            return $this->reject("Diese Client-ID gehört schon zu «{$other->module_key}».");
        }
        if (ClientBinding::query()->where('client_id', $client)->where('state', '!=', ClientBinding::REJECTED)->exists()) {
            return $this->reject('Diese Client-ID ist oder war fest einer Organisation zugeordnet (ident:binding list); das Modul braucht eine eigene.');
        }
        if (LoginServiceClients::reserved($client)) {
            return $this->reject('Diese Client-ID gehört zum Anmeldedienst selbst (ident:login-client list).');
        }
        $module->forceFill(['oidc_client_id' => $client])->save();
        $this->audit('module.client_set', null, ['module' => $module->module_key]);
        $this->info("{$module->module_key}: Client-ID gesetzt.");

        return self::SUCCESS;
    }

    private function show(ConnectedModule $m): int
    {
        $this->line("Modul:        {$m->module_key} (".($m->active ? 'aktiv' : 'inaktiv').')');
        $this->line("Basisadresse: {$m->base_url}");
        $this->line('Webhook:      '.($m->webhook_url ?? '–'));
        $this->line('Rollen:       '.(implode(', ', $m->roles()) ?: '–'));
        $this->line('Abonniert:    '.(implode(', ', $m->eventsConsumed()) ?: '–'));
        $this->line('Schlüssel:    '.($m->key_pending ? 'noch nicht ausgestellt (issue-key)' : ($m->signing_key_previous !== null ? 'Wechsel läuft (zwei gültig)' : 'einer gültig')));
        $this->line('Client-ID:    '.($m->oidc_client_id ?? '–'));
        $register = app(AccessRegister::class);
        $this->line('Rechte:       '.($register->current($m)->fingerprint ?? 'kein freigegebenes Manifest (Claim Version 1)')
            .(count($register->pending($m)) > 0 ? ' – '.count($register->pending($m)).' Fassung(en) warten auf Freigabe' : ''));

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
