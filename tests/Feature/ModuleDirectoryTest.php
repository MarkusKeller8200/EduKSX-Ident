<?php

namespace Tests\Feature;

use App\Access\AccessRegister;
use App\Models\ConnectedModule;
use App\Modules\ManifestFetcher;
use App\Modules\ModuleAddress;
use App\Modules\ModuleRejected;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Fetch\SafeFetch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Modulverzeichnis (#8): Registrieren mit Steckbrief, Abweisungen, SSRF-Schutz, Schlüsselwechsel, Auffrischen. */
final class ModuleDirectoryTest extends TestCase
{
    use RefreshDatabase;

    /** Antwort des Moduls für den nächsten Abruf: [Body, Status] oder «offline» (Http::fake hängt Stubs nur an). */
    private mixed $reply = [[], 404];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function () {
            if ($this->reply === 'offline') {
                return Http::failedConnection();
            }

            return Http::response($this->reply[0], $this->reply[1]);
        });
        // Namensauflösung ohne Netz: *.example zeigt auf eine öffentliche Adresse, intern.example auf eine private
        SafeFetch::resolveUsing(fn (string $host) => match ($host) {
            'intern.example' => ['10.0.0.5'],
            'v6.example' => ['fd00::1'],
            'gemischt.example' => ['93.184.216.34', '10.0.0.5'],
            'leer.example' => [],
            default => ['93.184.216.34'],
        });
    }

    /** @return array<string, mixed> */
    private function manifest(string $module = 'glossary', array $extra = []): array
    {
        return array_merge([
            'manifest_version' => '1',
            'module' => $module,
            'name' => 'EduKSX-Glossary',
            'version' => '1.0.0',
            'operation_mode' => 'central',
            'api_versions' => ['v1'],
            'standards' => ['db' => '1.2.1', 'api' => '1.1.1'],
            'roles' => ['reader', 'editor', 'admin'],
            'events_consumed' => ['ident.user.deleted', 'ident.role.changed'],
            'urls' => ['up' => '/up', 'health' => '/health'],
        ], $extra);
    }

    private function fakeManifest(array $manifest, int $status = 200): void
    {
        $this->reply = [$manifest, $status];
    }

    public function test_registers_module_with_valid_manifest(): void
    {
        $this->fakeManifest($this->manifest());

        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example/'])
            ->expectsOutputToContain('Rollen:       reader, editor, admin')
            ->expectsOutputToContain('Abonniert:    ident.user.deleted, ident.role.changed')
            ->assertSuccessful();

        $module = ConnectedModule::findByKey('glossary');
        $this->assertNotNull($module);
        $this->assertSame('https://glossary.example', $module->base_url);
        $this->assertSame('https://glossary.example/api/v1/platform-events', $module->webhook_url);
        $this->assertSame(['reader', 'editor', 'admin'], $module->roles());
        $this->assertTrue($module->consumes('ident.role.changed'));
        $this->assertFalse($module->consumes('ident.user.updated'));
        $this->assertSame(64, strlen($module->signing_key));
        // verschlüsselt gespeichert, nie im Klartext
        $this->assertStringNotContainsString($module->signing_key, (string) DB::table('modules')->value('signing_key'));
        $this->assertArrayNotHasKey('signing_key', $module->toArray());
        Http::assertSent(fn ($request) => $request->url() === 'https://glossary.example/.well-known/eduksx-module.json');
    }

    public function test_rejects_unknown_key_invalid_manifest_and_mismatch(): void
    {
        $this->fakeManifest($this->manifest());
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'fantasie', '--url' => 'https://x.example'])
            ->expectsOutputToContain('nicht im Modulregister')->assertFailed();
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'ident', '--url' => 'https://x.example'])->assertFailed();
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'codex', '--url' => 'https://x.example'])
            ->expectsOutputToContain('erwartet «codex»')->assertFailed();

        $this->fakeManifest($this->manifest(extra: ['roles' => ['Glossary-Editor']]));
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example'])
            ->expectsOutputToContain('Steckbrief ungültig')->assertFailed();

        $this->assertSame(0, ConnectedModule::query()->count());
    }

    public function test_rejects_bad_responses(): void
    {
        $this->fakeManifest(['nicht' => 'gefunden'], 404);
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example'])
            ->expectsOutputToContain('Antwort 404')->assertFailed();

        $this->reply = ['["liste"]', 200];
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example'])
            ->expectsOutputToContain('kein JSON-Objekt')->assertFailed();

        config(['ident.modules.max_bytes' => 10]);
        $this->fakeManifest($this->manifest());
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example'])
            ->expectsOutputToContain('zu gross')->assertFailed();

        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary'])->expectsOutputToContain('--url fehlt')->assertFailed();
        $this->artisan('ident:module', ['action' => 'add', '--url' => 'https://glossary.example'])->expectsOutputToContain('Modulschlüssel fehlt')->assertFailed();
    }

    /** Die Regeln prüft der Core; hier steht, dass alle Aufrufe von Ident sie anwenden und keine der früheren wegfällt (#266). */
    public function test_ssrf_protection(): void
    {
        foreach (['http://glossary.example', 'https://intern.example', 'https://v6.example', 'https://gemischt.example', 'https://127.0.0.1',
            'https://[::1]/x', 'https://user:pw@glossary.example', 'ftp://glossary.example', 'https://leer.example', 'kein-url', 'http://:80',
            'https://glossary.example:8443/x', 'https://[::ffff:127.0.0.1]/', 'https://[64:ff9b::7f00:1]/', 'https://[64:ff9b:1::7f00:1]/',
            'https://[2002:7f00:1::]/', 'https://[2001::1]/', 'https://[100::1]/', 'https://0.0.0.1', 'https://100.64.0.1', 'https://192.0.0.1',
            'https://198.18.0.1', 'https://169.254.169.254'] as $url) {
            $this->assertRejected($url);
        }

        // Webhook-Ziel geht ebenfalls durch den Schutz
        $this->fakeManifest($this->manifest());
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example', '--webhook' => 'https://intern.example/hook'])
            ->expectsOutputToContain('internes Netz')->assertFailed();

        // dev: http und interne Adressen erlaubt, in production nie
        config(['eduksx.fetch.allow_internal' => true]);
        $this->assertSame('', ModuleAddress::options('http://10.0.0.5:8080')['proxy']);
        $this->app['env'] = 'production';
        $this->assertRejected('http://10.0.0.5:8080');
    }

    public function test_calls_are_bound_to_the_checked_address(): void
    {
        $proxy = fn (?string $proxy) => config(['eduksx.fetch.proxy' => $proxy]);
        $options = function (): array {
            $seen = [];
            Http::globalMiddleware(function (callable $next) use (&$seen): callable {
                return function ($request, array $options) use ($next, &$seen) {
                    $seen = $options;

                    return $next($request, $options);
                };
            });
            $this->fakeManifest($this->manifest());
            app(ManifestFetcher::class)->fetch('glossary', 'https://glossary.example');

            return $seen;
        };
        $proxy(null);
        $direct = $options();
        $this->assertSame(['', false], [$direct['proxy'], $direct['allow_redirects']]);
        $this->assertSame([CURLOPT_RESOLVE => ['glossary.example:443:93.184.216.34']], $direct['curl']);

        $proxy('http://proxy.example:3128');
        $through = $options();
        $this->assertSame('http://proxy.example:3128', $through['proxy']);
        $this->assertSame([CURLOPT_CONNECT_TO => ['::93.184.216.34:443']], $through['curl'], 'der Proxy erhält die geprüfte Adresse');
    }

    private function assertRejected(string $url): void
    {
        try {
            ModuleAddress::options($url);
            $this->fail("{$url} hätte abgewiesen werden müssen.");
        } catch (ModuleRejected) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_key_rotation_keeps_two_keys_until_finished(): void
    {
        $this->fakeManifest($this->manifest());
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example'])->assertSuccessful();
        $old = ConnectedModule::findByKey('glossary')?->signing_key;

        $this->artisan('ident:module', ['action' => 'finish-rotation', 'module' => 'glossary'])->expectsOutputToContain('kein Schlüsselwechsel')->assertFailed();
        $this->artisan('ident:module', ['action' => 'rotate-key', 'module' => 'glossary'])->expectsOutputToContain('Neuer Schlüssel')->assertSuccessful();
        $module = ConnectedModule::findByKey('glossary');
        $this->assertNotNull($module);
        $this->assertSame([$module->signing_key, $old], $module->signingKeys());
        $this->assertNotSame($old, $module->signing_key);
        $this->artisan('ident:module', ['action' => 'rotate-key', 'module' => 'glossary'])->expectsOutputToContain('läuft schon')->assertFailed();
        $this->artisan('ident:module', ['action' => 'show', 'module' => 'glossary'])->expectsOutputToContain('Wechsel läuft')->assertSuccessful();

        $this->artisan('ident:module', ['action' => 'finish-rotation', 'module' => 'glossary'])->assertSuccessful();
        $module->refresh();
        $this->assertSame([$module->signing_key], $module->signingKeys());
    }

    public function test_refresh_activate_list_and_unknown(): void
    {
        $this->fakeManifest($this->manifest());
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example'])->assertSuccessful();
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example'])
            ->expectsOutputToContain('schon angeschlossen')->assertFailed();

        $this->fakeManifest($this->manifest(extra: ['roles' => ['reader']]));
        $this->artisan('ident:module', ['action' => 'refresh'])->expectsOutputToContain('glossary: Steckbrief aufgefrischt')->assertSuccessful();
        $this->assertSame(['reader'], ConnectedModule::findByKey('glossary')?->roles());

        // Fehler beim Auffrischen: letzter gültiger Steckbrief bleibt
        $this->fakeManifest([], 500);
        $this->artisan('ident:module', ['action' => 'refresh', 'module' => 'glossary'])->expectsOutputToContain('letzte gültige')->assertFailed();
        $this->assertSame(['reader'], ConnectedModule::findByKey('glossary')?->roles());

        $this->artisan('ident:module', ['action' => 'deactivate', 'module' => 'glossary'])->assertSuccessful();
        $this->assertFalse(ConnectedModule::findByKey('glossary')?->active);
        $this->artisan('ident:module', ['action' => 'refresh'])->doesntExpectOutputToContain('glossary:')->assertSuccessful();
        $this->artisan('ident:module', ['action' => 'list'])->expectsOutputToContain('inaktiv')->assertSuccessful();
        $this->artisan('ident:module', ['action' => 'activate', 'module' => 'glossary'])->assertSuccessful();
        $this->assertTrue(ConnectedModule::query()->active()->exists());

        $this->artisan('ident:module', ['action' => 'show', 'module' => 'codex'])->expectsOutputToContain('nicht angeschlossen')->assertFailed();
        $this->artisan('ident:module', ['action' => 'loeschen', 'module' => 'glossary'])->expectsOutputToContain('Unbekannte Aktion')->assertFailed();
    }

    public function test_connection_error(): void
    {
        $this->reply = 'offline';
        $this->expectException(ModuleRejected::class);
        $this->expectExceptionMessage('nicht erreichbar');
        $this->app->make(ManifestFetcher::class)->fetch('glossary', 'https://glossary.example');
    }

    public function test_reads_the_core_example_with_access_and_waits_for_approval(): void
    {
        // Beispiel aus eduksx/core (Core #344): Steckbrief mit Abschnitt `access`, nur über HTTPS von der registrierten Adresse
        $example = json_decode((string) file_get_contents(base_path('vendor/eduksx/core/resources/spec/v1/examples/module-manifest/valid/mit-berechtigungsmanifest.json')), true);
        $this->fakeManifest($example);

        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example/'])->assertSuccessful();

        $module = ConnectedModule::findByKey('glossary');
        $this->assertNotNull($module);
        $register = app(AccessRegister::class);
        $pending = $register->pending($module);
        $this->assertCount(1, $pending);
        $this->assertSame(AccessManifest::fingerprint($example['access']), $pending[0]->fingerprint, 'Fingerabdruck abgeglichen');
        $this->assertNull($register->current($module)?->fingerprint, 'neue Rechte erst nach Freigabe (R29, E74)');
        $this->assertFalse($register->approve($module, str_repeat('0', 64), 'test-op'), 'nur der geprüfte Fingerabdruck gibt frei');
        $this->assertTrue($register->approve($module, $pending[0]->fingerprint, 'test-op'));
        $this->assertSame($pending[0]->fingerprint, $register->current($module)?->fingerprint);

        $this->expectException(ModuleRejected::class);
        ModuleAddress::options('http://glossary.example/.well-known/eduksx-module.json');
    }

    /** Core 0.13 (#216): Rechteübersicht und Vergabe im Modul sind freiwillige Schlüssel des Berechtigungsmanifests. */
    public function test_reads_the_optional_role_lists_of_core_0_13(): void
    {
        $example = json_decode((string) file_get_contents(base_path('vendor/eduksx/core/resources/spec/v1/examples/module-manifest/valid/mit-berechtigungsmanifest.json')), true);
        $ability = ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'],
            'sensitive' => false, 'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => true,
            'scope_types' => ['organization'], 'label' => 'Begriffe lesen'];
        $example['access'] = ['schema' => 2, 'mode' => 'organization', 'abilities' => ['terms.read' => $ability,
            'terms.view_file' => [...$ability, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                'sensitive' => true, 'approval' => true, 'step_up' => true, 'expiry_required' => true, 'label' => 'Akten lesen']],
            'roles' => ['reader' => ['terms.read'], 'filer' => ['terms.view_file']], 'function_roles' => ['pedagogy.teacher' => ['reader']],
            'overview_roles' => ['reader'], 'assignable_roles' => ['reader']];
        $this->fakeManifest($example);
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example/'])->assertSuccessful();
        $module = ConnectedModule::findByKey('glossary');
        $this->assertNotNull($module);
        $register = app(AccessRegister::class);
        $this->assertTrue($register->approve($module, $register->pending($module)[0]->fingerprint, 'test-op'));
        $this->assertSame(['reader'], $register->current($module)?->access['assignable_roles'] ?? null);
        $this->assertSame(['reader'], $register->current($module)->access['overview_roles'] ?? null);

        // eine ausgeschlossene Rolle weist den ganzen Steckbrief ab (VM3)
        $example['access']['assignable_roles'] = ['filer'];
        $this->fakeManifest($example);
        $this->expectException(ModuleRejected::class);
        $this->expectExceptionMessage('assignable_roles');
        $this->app->make(ManifestFetcher::class)->fetch('glossary', 'https://glossary.example');
    }
}
