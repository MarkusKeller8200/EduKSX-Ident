<?php

namespace Tests;

use App\Accounts\DeletionRegister;
use App\Models\ConnectedModule;
use EduKSX\Core\Fetch\SafeFetch;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Namensauflösung ohne Netz: Testnamen zeigen auf eine öffentliche Adresse (SSRF-Schutz, #8)
        SafeFetch::resolveUsing(fn (string $host) => ['93.184.216.34']);
        // nie nach aussen: Ohne `Http::fake()` scheitert ein Aufruf sofort am geschlossenen Port, statt die Adresse oben zu erreichen
        config(['eduksx.fetch' => ['internal_hosts' => [], 'allow_internal' => false, 'proxy' => 'http://127.0.0.1:9']]);
        // Löschregister (#81) je Test in einer eigenen Datei, nicht im Speicher der Anwendung
        $this->deletionRegister = tempnam(sys_get_temp_dir(), 'ident-loeschregister-');
        config(['ident.deletion_register' => $this->deletionRegister]);
    }

    protected string $deletionRegister = '';

    protected function tearDown(): void
    {
        SafeFetch::resolveUsing(null);
        foreach (['', '.state', '.state.tmp', '.tmp'] as $suffix) {
            if ($this->deletionRegister !== '' && is_file($this->deletionRegister.$suffix)) {
                unlink($this->deletionRegister.$suffix);
            }
        }
        parent::tearDown();
    }

    /** @return list<array<string, string>> Einträge des Löschregisters */
    protected function registerEntries(): array
    {
        return app(DeletionRegister::class)->entries();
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
