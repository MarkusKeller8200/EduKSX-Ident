<?php

namespace Tests;

use App\Models\ConnectedModule;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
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
