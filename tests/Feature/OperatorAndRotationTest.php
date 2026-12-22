<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ConnectedModule;
use App\Models\Membership;
use App\Models\Organization;
use App\Modules\UrlGuard;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Betreiberbefehle im Sicherheitsprotokoll (#77), Schlüsselwechsel mit Frist (#76), Proxy-Optionen (#78). */
final class OperatorAndRotationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(['manifest_version' => '1', 'module' => 'glossary', 'name' => 'G', 'version' => '1.0.0',
            'operation_mode' => 'central', 'api_versions' => ['v1'], 'standards' => ['db' => '1.2.1', 'api' => '1.1.1'],
            'roles' => ['reader'], 'urls' => ['up' => '/up', 'health' => '/health']]));
    }

    public function test_changing_commands_need_an_operator(): void
    {
        config(['ident.operator' => null]);
        foreach ([['ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example']],
            ['ident:organization', ['name' => 'Schule X']], ['ident:revoke', ['membership' => 'x']],
            ['ident:roles', ['membership' => 'x', '--clear' => true]], ['ident:confirm', ['membership' => 'x']],
            ['ident:events', ['action' => 'retry', '--failed' => true]],
            ['ident:module', ['action' => 'add', 'module' => 'glossary', '--operator' => 'Max Muster']]] as [$command, $args]) {
            $this->artisan($command, $args)->expectsOutputToContain('Betreiberkennung')->assertExitCode(2);
        }
        $this->artisan('ident:module', ['action' => 'list'])->assertSuccessful();   // lesen ohne Kennung
        $this->assertSame(0, DB::table('security_events')->count());
    }

    public function test_operator_actions_are_in_the_security_log_without_secrets(): void
    {
        $this->artisan('ident:module', ['action' => 'add', 'module' => 'glossary', '--url' => 'https://glossary.example', '--operator' => 'mk'])->assertSuccessful();
        $this->artisan('ident:organization', ['name' => 'Schule Log'])->assertSuccessful();
        $org = Organization::query()->sole();
        $account = Account::query()->create(['issuer' => 'https://ident.example', 'subject' => 'z-77']);
        $m = Membership::query()->create(['account_id' => $account->id, 'organization_id' => $org->id, 'status' => 'proposed',
            'org_role' => 'member', 'source' => 'manual']);
        $this->artisan('ident:confirm', ['membership' => $m->id, '--role' => ['glossary:reader']])->assertSuccessful();
        $this->artisan('ident:roles', ['membership' => $m->id, '--clear' => true])->assertSuccessful();
        $this->artisan('ident:revoke', ['membership' => $m->id])->assertSuccessful();
        $this->artisan('ident:module', ['action' => 'rotate-key', 'module' => 'glossary'])->assertSuccessful();

        $rows = DB::table('security_events')->orderBy('id')->get();
        $this->assertSame(['ident.module.added', 'ident.organization.created', 'ident.membership.confirmed',
            'ident.membership.roles_changed', 'ident.membership.revoked', 'ident.module.key_rotated'], $rows->pluck('action')->all());
        $this->assertSame('Betreiber mk', $rows[0]->reason);
        $this->assertSame('Betreiber test-op', $rows[1]->reason);
        $this->assertSame($org->id, $rows[2]->organization_id);
        $this->assertSame(['operator'], $rows->pluck('actor_type')->unique()->values()->all());
        $key = (string) ConnectedModule::findByKey('glossary')?->signing_key;
        $this->assertFalse($rows->contains(fn ($r) => str_contains((string) $r->details, $key)), 'kein Schlüssel im Protokoll');
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    public function test_key_rotation_expires_after_deadline(): void
    {
        config(['ident.modules.rotation_days' => 7]);
        $module = $this->connectModule('glossary');
        $this->artisan('ident:module', ['action' => 'rotate-key', 'module' => 'glossary'])->assertSuccessful();
        $module->refresh();
        $this->assertCount(2, $module->signingKeys());
        $this->artisan('ident:module', ['action' => 'list'])->expectsOutputToContain('läuft seit')->assertSuccessful();

        $this->travel(8)->days();
        $this->assertTrue($module->rotationExpired());
        $this->assertCount(1, $module->signingKeys(), 'alter Schlüssel nach Ablauf ungültig');
        $this->artisan('ident:module', ['action' => 'list'])->expectsOutputToContain('abgelaufen')->assertSuccessful();

        $this->artisan('ident:module', ['action' => 'refresh'])->expectsOutputToContain('nach Ablauf der Frist abgeschlossen')->assertSuccessful();
        $module->refresh();
        $this->assertNull($module->signing_key_previous);
        $this->assertNull($module->signing_key_rotated_at);
    }

    public function test_http_options_bind_to_checked_address_or_use_configured_proxy(): void
    {
        config(['ident.modules.proxy' => null]);
        $target = ['host' => 'glossary.example', 'port' => 443, 'ip' => '2606:4700::1111'];
        $this->assertSame(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ['glossary.example:443:[2606:4700::1111]']]], UrlGuard::httpOptions($target));
        config(['ident.modules.proxy' => 'http://proxy.intern:3128']);
        $this->assertSame(['proxy' => 'http://proxy.intern:3128'], UrlGuard::httpOptions($target));
    }
}
