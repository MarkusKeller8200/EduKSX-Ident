<?php

namespace Tests;

use App\Models\ConnectedModule;
use App\Modules\UrlGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Namensauflösung ohne Netz: Testnamen zeigen auf eine öffentliche Adresse (SSRF-Schutz, #8)
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => ['93.184.216.34'], false));
        // Löschregister (#81) je Test in einer eigenen Datei, nicht im Speicher der Anwendung
        $this->deletionRegister = tempnam(sys_get_temp_dir(), 'ident-loeschregister-');
        config(['ident.deletion_register' => $this->deletionRegister]);
    }

    protected string $deletionRegister = '';

    protected function tearDown(): void
    {
        if ($this->deletionRegister !== '' && is_file($this->deletionRegister)) {
            unlink($this->deletionRegister);
        }
        parent::tearDown();
    }

    /** @return list<array<string, string>> Einträge des Löschregisters */
    protected function registerEntries(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->deletionRegister)));

        return array_values(array_map(fn (string $l) => (array) json_decode($l, true), $lines));
    }

    /**
     * Modul im Modulverzeichnis mit Rollen und Abonnements anlegen (#8, #12), ohne Abruf des Steckbriefs.
     *
     * @param  list<string>  $roles
     * @param  list<string>  $events
     */
    protected function connectModule(string $key = 'glossary', array $roles = ['reader', 'editor', 'admin'], array $events = []): ConnectedModule
    {
        return ConnectedModule::query()->create([
            'module_key' => $key,
            'base_url' => "https://{$key}.example",
            'webhook_url' => "https://{$key}.example/api/v1/platform-events",
            'signing_key' => str_repeat('k', 32).$key,
            'active' => true,
            'manifest' => ['module' => $key, 'roles' => $roles, 'events_consumed' => $events],
        ]);
    }
}
